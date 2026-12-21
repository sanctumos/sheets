/* Sanctum Sheets - the always-editable workbook grid (VISUAL-SPEC §5, named exception §0.3). Vanilla JS, no build.
 *
 * Core: the JSON data island (#sheet-grid-data) → state; a windowed tbody (200-row blocks from /api/grid-rows.php,
 * spacer rows for the rest, aria-rowcount = matched + 1); selection (cell, rectangle, whole rows); the §5.4 keyboard;
 * inline editors that commit ONE row update with that row's version (shipped update-row); Saving…/Saved/⚠ Not saved
 * with a 10s retry and beforeunload; copy / cut / paste / clear (§5.5) as one /api/batch-update-rows.php request,
 * formula cells skipped with "3 cells skipped — formula column", 1,000-row cap, type-checked, `=` as text; the
 * in-session undo stack (§5.6, depth 100, version-checked, never a silent overwrite); 409 banners (§5.14); the silent
 * lease (§5.13: acquire on first commit if nobody else holds it, never force, 60s heartbeat, release + session-end
 * revision after 5 min idle or on pagehide via sendBeacon); the inline title (§5.1); name box + fx (§5.2); the record
 * card (§5.12); the personal view (URL + localStorage, §5.9) and the no-jump `≠ filter` rule; footer aggregates from
 * /api/table-footer.php; and ⌘K row-hit jumps (§15). Menus, popovers, column/table actions, Share and the drawer's
 * History live in grid-panels.js, which uses window.SheetsGrid.
 * Nothing animates in the grid (§16.7). */
(function () {
  'use strict';
  var dataEl = document.getElementById('sheet-grid-data');
  var section = document.getElementById('sheet-workbook');
  if (!dataEl || !section) { return; }
  var D;
  try { D = JSON.parse(dataEl.textContent || '{}'); } catch (e) { return; }

  // ------------------------------------------------------------------ utilities
  function $(id) { return document.getElementById(id); }
  function csrf() { var m = document.querySelector('meta[name="csrf-token"]'); return m ? m.getAttribute('content') : ''; }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function plural(n, one, many) { return n + ' ' + (n === 1 ? one : (many || one + 's')); }
  function isMobile() { return window.matchMedia('(max-width: 767.98px)').matches; }
  function bs() { return window.bootstrap; }

  /** JSON API call. Resolves {ok, status, json}; rejects only on a network failure. */
  function api(method, url, body) {
    var opts = { method: method, credentials: 'same-origin', headers: { Accept: 'application/json' } };
    if (body !== undefined) {
      opts.headers['Content-Type'] = 'application/json';
      opts.headers['X-CSRF-Token'] = csrf();
      opts.body = JSON.stringify(body);
    }
    return fetch(url, opts).then(function (r) {
      return r.json().catch(function () { return {}; }).then(function (j) { return { ok: r.ok, status: r.status, json: j || {} }; });
    });
  }
  function errMsg(res) { return (res && res.json && (res.json.error || (res.json.error_object && res.json.error_object.message))) || 'Something went wrong.'; }
  function errCode(res) { return res && res.json && res.json.error_object ? res.json.error_object.code : ''; }

  // ------------------------------------------------------------------ toast (#sheet-toast): one at a time, 8s, optional Undo
  var toastTimer = null;
  /** undo: a function, or {action, fields} for a CSRF-protected POST (e.g. restore a revision). */
  function toast(message, undo) {
    var host = $('sheet-toast');
    if (!host) { return; }
    host.textContent = '';
    clearTimeout(toastTimer);
    var t = document.createElement('div');
    t.className = 'sheet-toast';
    t.setAttribute('role', 'status');
    t.setAttribute('data-toast', '');
    var msg = document.createElement('span');
    msg.className = 'sheet-toast__msg';
    msg.textContent = message;
    t.appendChild(msg);
    if (typeof undo === 'function') {
      var b = document.createElement('button');
      b.type = 'button';
      b.className = 'btn btn-link btn-sm sheet-toast__undo';
      b.textContent = 'Undo';
      b.addEventListener('click', function () { close(); undo(); });
      t.appendChild(b);
    } else if (undo && undo.action) {
      var f = document.createElement('form');
      f.method = 'post';
      f.action = undo.action;
      f.className = 'd-inline m-0';
      var fields = Object.assign({ csrf_token: csrf() }, undo.fields || {});
      Object.keys(fields).forEach(function (k) {
        var i = document.createElement('input');
        i.type = 'hidden'; i.name = k; i.value = String(fields[k]);
        f.appendChild(i);
      });
      var sb = document.createElement('button');
      sb.type = 'submit';
      sb.className = 'btn btn-link btn-sm sheet-toast__undo';
      sb.textContent = 'Undo';
      f.appendChild(sb);
      t.appendChild(f);
    }
    var x = document.createElement('button');
    x.type = 'button';
    x.className = 'btn-close btn-sm ms-1';
    x.setAttribute('aria-label', 'Dismiss');
    x.addEventListener('click', close);
    t.appendChild(x);
    host.appendChild(t);
    function close() { clearTimeout(toastTimer); if (t.parentNode) { t.parentNode.removeChild(t); } }
    toastTimer = setTimeout(close, 8000);
    t.addEventListener('focusin', function () { clearTimeout(toastTimer); });
  }
  /** A toast that survives the reload after a structural change. */
  function toastAfterReload(message, undo) {
    try { sessionStorage.setItem('sheet.toast', JSON.stringify({ message: message, undo: undo || null })); } catch (e) { /* private mode */ }
  }
  function takeReloadToast() {
    try {
      var t = JSON.parse(sessionStorage.getItem('sheet.toast') || 'null');
      sessionStorage.removeItem('sheet.toast');
      if (t && t.message) { toast(t.message, t.undo); }
    } catch (e) { /* ignore */ }
  }

  // ------------------------------------------------------------------ number display (§5.16)
  var nfCache = {};
  /** Stored precision with locale grouping: no rounding, no added trailing zeros (§5.16). */
  function fmtNumber(s) {
    s = String(s);
    if (!/^[+-]?(\d+(\.\d*)?|\.\d+)$/.test(s)) { return s; }
    var nf = nfCache.fmt;
    if (!nf) {
      try {
        nf = nfCache.fmt = new Intl.NumberFormat(undefined, { useGrouping: true, maximumFractionDigits: 20 });
      } catch (e) {
        return s;
      }
    }
    try { return nf.format(s.charAt(0) === '+' ? s.slice(1) : s); } catch (e) { return s; }
  }

  // ------------------------------------------------------------------ state
  var WB = D.workbook;
  var trashed = !!WB.trashed;
  var TABLE = D.table;
  var userId = D.user.id;
  var COLS = (D.columns || []).slice();
  var colById = {};
  COLS.forEach(function (c) { colById[c.id] = c; });
  var view = { sort: D.view.sort || null, f: (D.view.f || []).slice(), hide: (D.view.hide || []).slice() };
  var visible = [];
  var rows = [];            // display index -> row {id, version, cells, errors, miss, conflict, pinned}
  var rowById = {};
  var count = 0;            // rows in the current display (matched + rows appended this session)
  var tableTotal = D.total;
  var blocks = {};          // block index -> 'loading' | 'loaded'
  var BLOCK = (D.limits && D.limits.window) || 200;
  var myVersion = {};       // row id -> the version our own last write produced (§5.6)
  var sel = null;           // {r, c, r2, c2, rows:bool}
  var editing = null;
  var grid = $('sheet-grid');
  var scroller = $('sheet-grid-scroll');
  var tbody = grid ? grid.tBodies[0] : null;
  var renderedRange = [0, 0];

  function computeVisible() {
    visible = COLS.filter(function (c, i) { return i === 0 || view.hide.indexOf(c.slug) < 0; });
  }
  computeVisible();
  function colIndex(colId) { for (var i = 0; i < visible.length; i++) { if (visible[i].id === colId) { return i; } } return -1; }
  function letter(i) { var s = ''; for (var n = i + 1; n > 0; n = Math.floor((n - 1) / 26)) { s = String.fromCharCode(65 + (n - 1) % 26) + s; } return s; }
  function rowName(row) {
    var first = COLS[0];
    var v = row && first ? String(row.cells[first.id] || '') : '';
    return v === '' ? '(blank)' : v.replace(/\s+/g, ' ').slice(0, 80);
  }
  function filterActive() { return view.f.length > 0; }

  function setRows(offset, list, errors) {
    list.forEach(function (r, i) {
      var idx = offset + i;
      var existing = rowById[r.id];
      if (existing && existing.idx !== undefined && existing.idx !== idx) { return; } // no-jump: a row keeps its place
      r.errors = (errors && errors[r.id]) || {};
      r.idx = idx;
      rows[idx] = r;
      rowById[r.id] = r;
    });
  }
  function updateRow(live, errors) {
    var r = rowById[live.id];
    if (!r) { return null; }
    r.version = live.version;
    r.cells = live.cells;
    r.errors = (errors && (errors[live.id] || errors[String(live.id)])) || {};
    return r;
  }

  // ------------------------------------------------------------------ personal view: URL + localStorage (§5.9)
  var viewKey = TABLE ? 'sheet.view.' + userId + '.' + TABLE.id : '';
  function viewQuery(v) {
    var p = [];
    if (v.sort) { p.push('sort=' + encodeURIComponent(v.sort)); }
    v.f.forEach(function (f) { p.push('f=' + encodeURIComponent(f)); });
    if (v.hide.length) { p.push('hide=' + encodeURIComponent(v.hide.join(','))); }
    return p.join('&');
  }
  function pageUrl(extra) {
    var q = 'id=' + WB.id + (TABLE ? '&t=' + encodeURIComponent(TABLE.slug) : '');
    var vq = viewQuery(view);
    return '/admin/workbook.php?' + q + (vq ? '&' + vq : '') + (extra || '');
  }
  function persistView() {
    if (!TABLE) { return; }
    history.replaceState(null, '', pageUrl());
    try { localStorage.setItem(viewKey, JSON.stringify(view)); } catch (e) { /* ignore */ }
    if (window.SheetsShell) { window.SheetsShell.setContext({ filter_active: filterActive() }); }
  }

  // ------------------------------------------------------------------ rendering
  function cellInner(c, v, err, ro) {
    if (err) { return '<span class="sheet-cell__err" aria-hidden="true">⚠</span><span class="visually-hidden">Error: ' + esc(err) + '</span>'; }
    v = v == null ? '' : String(v);
    switch (c.col_type) {
      case 'checkbox':
        return '<input type="checkbox" class="sheet-check" tabindex="-1" aria-label="' + esc(c.name) + '"' + (v === '1' ? ' checked' : '') + (ro ? ' disabled' : '') + '>';
      case 'single_select': {
        if (v === '') { return ''; }
        var slot = 1;
        (c.options || []).forEach(function (o) { if (o.label === v) { slot = o.slot; } });
        return '<span class="sheet-opt" data-slot="' + slot + '">' + esc(v) + '</span>';
      }
      case 'number': return esc(v === '' ? '' : fmtNumber(v));
      case 'text': return esc(v.replace(/\r\n|\r|\n/g, '↵'));
      default: return esc(v);
    }
  }
  function cellReadonly(c) { return trashed || c.formula !== null; }
  function cellHtml(row, c, ci) {
    var v = row.cells[c.id];
    var err = row.errors[c.id] || null;
    var active = sel && sel.r === row.idx && sel.c === ci;
    var inSel = inSelection(row.idx, ci);
    var unsaved = pendingFor(row.id, c.id);
    return '<td class="sheet-cell" role="gridcell" data-column-id="' + c.id + '" data-col-type="' + c.col_type + '" aria-selected="' + (inSel ? 'true' : 'false') + '"'
      + ' aria-readonly="' + (cellReadonly(c) ? 'true' : 'false') + '" data-error="' + (err ? '1' : '0') + '"' + (err ? ' title="' + esc(err) + '"' : '')
      + (active ? ' data-active="1"' : '') + (unsaved ? ' data-unsaved="1"' : '') + ' tabindex="' + (active ? '0' : '-1') + '">' + cellInner(c, unsaved ? unsaved.value : v, unsaved ? null : err, cellReadonly(c)) + '</td>';
  }
  function rowHtml(row) {
    var n = row.idx + 1;
    var gutterActive = sel && (sel.r === row.idx || (sel.rows && inRowSel(row.idx)));
    var h = '<tr class="sheet-row" role="row" data-row-id="' + row.id + '" data-row-version="' + row.version + '" aria-rowindex="' + (n + 1) + '"'
      + ' data-filter-miss="' + (row.miss ? '1' : '0') + '" data-conflict="' + (row.conflict ? '1' : '0') + '"' + (sel && sel.rows && inRowSel(row.idx) ? ' aria-selected="true"' : '') + '>'
      + '<th class="sheet-gutter" role="rowheader" scope="row"' + (gutterActive ? ' data-active="1"' : '') + '><span class="sheet-gutter__n">' + n + '</span>'
      + (row.miss ? '<span class="sheet-miss">≠ filter</span>' : '')
      + '<button type="button" class="sheet-gutter__card" tabindex="-1" aria-label="Open row ' + n + '">⤢</button></th>';
    for (var i = 0; i < visible.length; i++) { h += cellHtml(row, visible[i], i); }
    return h + '<td class="sheet-cell-pad" aria-hidden="true"></td></tr>';
  }
  function rowH() {
    var v = parseFloat(getComputedStyle(grid).getPropertyValue('--sheet-row-h'));
    return v > 0 ? v : 32;
  }
  function spacer(n) {
    return n > 0 ? '<tr class="sheet-spacer" aria-hidden="true"><td colspan="' + (visible.length + 2) + '" style="height:' + (n * rowH()) + 'px"></td></tr>' : '';
  }
  function renderBody(force) {
    if (!tbody) { return; }
    var h = rowH();
    var top = Math.max(0, Math.floor(scroller.scrollTop / h));
    var screen = Math.ceil(scroller.clientHeight / h) + 1;
    var start = Math.max(0, top - BLOCK);
    var end = Math.min(count, top + screen + BLOCK);
    if (!force && start === renderedRange[0] && end === renderedRange[1]) { return; }
    renderedRange = [start, end];
    var html = spacer(start);
    var gap = 0;
    for (var i = start; i < end; i++) {
      if (rows[i]) { html += spacer(gap); gap = 0; html += rowHtml(rows[i]); } else { gap++; }
    }
    html += spacer(gap) + spacer(count - end);
    if (!trashed) {
      html += '<tr class="sheet-row-add"><th class="sheet-gutter" scope="row"><button type="button" class="sheet-row-add__btn" data-action="add-row" aria-label="Add row" tabindex="-1">+</button></th><td colspan="' + (visible.length + 1) + '" aria-hidden="true"></td></tr>';
    }
    var hadFocus = grid.contains(document.activeElement) && !editing;
    tbody.innerHTML = html;
    grid.setAttribute('aria-rowcount', String(count + 1));
    if (hadFocus) { focusActive(); }
    ensureBlocks(start, end);
  }
  function renderRow(row) {
    if (!row || !tbody) { return; }
    var tr = tbody.querySelector('tr[data-row-id="' + row.id + '"]');
    if (!tr) { return; }
    var tmp = document.createElement('tbody');
    tmp.innerHTML = rowHtml(row);
    var hadFocus = tr.contains(document.activeElement) && !editing;
    tr.parentNode.replaceChild(tmp.firstChild, tr);
    if (hadFocus) { focusActive(); }
  }
  function headerHtml() {
    var sort = view.sort ? { col: view.sort.replace(/^-/, ''), desc: view.sort.charAt(0) === '-' } : null;
    var h = '<tr role="row" aria-rowindex="1"><th class="sheet-gutter sheet-corner" scope="col"><span class="visually-hidden">Row</span></th>';
    visible.forEach(function (c, i) {
      var glyph = c.formula !== null ? '=' : { text: 'Aa', number: '#', date: '📅', checkbox: '☑', single_select: '◉' }[c.col_type];
      var label = c.name + ', ' + TYPE_LABEL[c.col_type] + (c.formula !== null ? ', formula' : '');
      var as = sort && sort.col === c.slug ? (sort.desc ? 'descending' : 'ascending') : 'none';
      var active = sel && sel.c === i && !sel.rows ? ' data-active="1"' : '';
      h += '<th class="sheet-col" role="columnheader" scope="col" data-column-id="' + c.id + '" data-col-type="' + c.col_type + '" data-formula="' + (c.formula !== null ? '1' : '0') + '"'
        + ' aria-sort="' + as + '" aria-label="' + esc(label) + '" tabindex="-1"' + active + '><div class="sheet-col__inner"><span class="sheet-col__letter" aria-hidden="true">' + letter(i) + '</span>'
        + '<span class="sheet-col__glyph" aria-hidden="true">' + glyph + '</span><span class="sheet-col__name">' + esc(c.name) + '</span>'
        + '<button type="button" class="sheet-col__menu" aria-label="' + esc(c.name) + ' column menu" aria-haspopup="menu" tabindex="-1">▾</button></div>'
        + '<span class="sheet-col__resize" aria-hidden="true"></span></th>';
    });
    h += '<th class="sheet-col-add">' + (trashed ? '' : '<button type="button" class="sheet-col-add__btn" id="sheet-col-add-btn" aria-label="Add column" aria-haspopup="dialog">+</button>') + '</th></tr>';
    grid.tHead.innerHTML = h;
    grid.setAttribute('aria-colcount', String(visible.length + 1));
    applyWidths();
  }
  var TYPE_LABEL = { text: 'Text', number: 'Number', date: 'Date', checkbox: 'Checkbox', single_select: 'Select' };

  // Personal column widths: localStorage['sheet.colw.{user}.{table}'] (§3), never stored in the workbook.
  var widthKey = TABLE ? 'sheet.colw.' + userId + '.' + TABLE.id : '';
  var widths = {};
  try { widths = JSON.parse(localStorage.getItem(widthKey) || '{}') || {}; } catch (e) { widths = {}; }
  function applyWidths() {
    if (!grid) { return; }
    var cg = grid.querySelector('colgroup');
    if (!cg) { cg = document.createElement('colgroup'); grid.insertBefore(cg, grid.firstChild); }
    var html = '<col class="sheet-colw-gutter">';
    visible.forEach(function (c) { html += '<col' + (widths[c.id] ? ' style="width:' + widths[c.id] + 'px"' : ' class="sheet-colw"') + '>'; });
    cg.innerHTML = html + '<col class="sheet-colw-add">';
    syncFooter();
  }
  function setWidth(colId, px) {
    widths[colId] = Math.max(64, Math.min(480, Math.round(px)));
    try { localStorage.setItem(widthKey, JSON.stringify(widths)); } catch (e) { /* ignore */ }
    applyWidths();
  }

  // ------------------------------------------------------------------ windowed fetch (§5.15)
  function gridQuery(extra) {
    var vq = viewQuery({ sort: view.sort, f: view.f, hide: [] });
    return '/api/grid-rows.php?table_id=' + TABLE.id + (vq ? '&' + vq : '') + (extra || '');
  }
  function fetchWindow(offset, limit) {
    return api('GET', gridQuery('&offset=' + offset + '&limit=' + limit)).then(function (res) {
      if (!res.ok) { throw res; }
      setRows(offset, res.json.data.rows, res.json.data.errors);
      tableTotal = res.json.meta.total;
      return res;
    });
  }
  function ensureBlocks(start, end) {
    if (!TABLE) { return; }
    for (var b = Math.floor(start / BLOCK); b * BLOCK < Math.min(end, count); b++) {
      if (blocks[b]) { continue; }
      var missing = false;
      for (var i = b * BLOCK; i < Math.min(count, (b + 1) * BLOCK); i++) { if (!rows[i]) { missing = true; break; } }
      if (!missing) { blocks[b] = 'loaded'; continue; }
      blocks[b] = 'loading';
      (function (b) {
        fetchWindow(b * BLOCK, BLOCK).then(function () { blocks[b] = 'loaded'; renderBody(true); }, function () { delete blocks[b]; });
      })(b);
    }
  }
  /** Make sure rows [start, start+n) are loaded (paste, keyboard jumps). */
  function ensureLoaded(start, n) {
    var need = [];
    for (var i = start; i < Math.min(count, start + n); i++) { if (!rows[i]) { need.push(i); } }
    if (!need.length) { return Promise.resolve(); }
    var from = need[0], to = need[need.length - 1] + 1, chain = Promise.resolve();
    for (var o = from; o < to; o += 1000) {
      (function (o) { chain = chain.then(function () { return fetchWindow(o, Math.min(1000, to - o)); }); })(o);
    }
    return chain;
  }
  /** Reload everything for a view change: reset windows, keep nothing pinned unless asked. */
  function reloadView(pinned) {
    rows = []; rowById = {}; blocks = {}; renderedRange = [-1, -1];
    return fetchWindow(0, BLOCK).then(function (res) {
      count = res.json.meta.matched;
      (pinned || []).forEach(function (p) {
        if (!rowById[p.id]) { p.miss = true; p.idx = count; rows[count] = p; rowById[p.id] = p; count++; }
      });
      blocks[0] = 'loaded';
      computeVisible();
      headerHtml();
      if (sel && (!count || !visible.length)) { sel = null; }
      if (sel) { sel.r = Math.min(sel.r, Math.max(0, count - 1)); sel.r2 = sel.r; sel.c = Math.min(sel.c, visible.length - 1); sel.c2 = sel.c; sel.rows = false; }
      renderBody(true);
      renderChips();
      renderCount();
      loadFooter();
      // §5.2: the name box and fx follow the (clamped) active cell in the new view — never the old view's address.
      afterSelect();
      if (window.SheetsPanels && window.SheetsPanels.viewChanged) { window.SheetsPanels.viewChanged(); }
    });
  }
  function setView(next, pinned) {
    view = { sort: next.sort || null, f: (next.f || []).slice(), hide: (next.hide || []).slice() };
    persistView();
    return reloadView(pinned);
  }

  // ------------------------------------------------------------------ footer (§5.10, §6.7)
  function renderCount() {
    var el = $('sheet-rowcount');
    if (!el) { return; }
    if (filterActive()) {
      el.innerHTML = esc(count.toLocaleString()) + ' of ' + esc(tableTotal.toLocaleString()) + ' rows · <button type="button" class="btn btn-link btn-sm p-0 align-baseline" data-action="clear-filter">Clear filter</button>';
    } else {
      el.textContent = plural(count, 'row').replace(/^\d+/, count.toLocaleString());
    }
  }
  var footers = [];
  var AGG_LABEL = { sum: 'Sum', count: 'Count', average: 'Average', min: 'Min', max: 'Max' };
  function loadFooter() {
    if (!TABLE || !COLS.some(function (c) { return c.footer; })) { footers = []; syncFooter(); return; }
    var vq = viewQuery({ sort: null, f: view.f, hide: [] });
    api('GET', '/api/table-footer.php?table_id=' + TABLE.id + (vq ? '&' + vq : '')).then(function (res) {
      if (res.ok) { footers = res.json.data.footers || []; syncFooter(); }
    }, function () { /* offline: keep the last values */ });
  }
  function syncFooter() {
    var host = document.querySelector('[data-footer-aggs]');
    if (!host || !grid) { return; }
    var html = '';
    footers.forEach(function (f) {
      var c = colById[f.column_id];
      var i = c ? colIndex(c.id) : -1;
      if (i < 0) { return; }
      var th = grid.tHead && grid.tHead.querySelector('th.sheet-col[data-column-id="' + c.id + '"]');
      if (!th) { return; }
      var label = c.col_type === 'checkbox' && f.aggregate === 'count' ? 'Checked' : AGG_LABEL[f.aggregate];
      if (filterActive()) { label += ' · ' + plural(count, 'row').replace(/^\d+/, count.toLocaleString()); }
      var v = f.value == null ? '—' : (c.col_type === 'date' && f.aggregate !== 'count' ? String(f.value) : fmtNumber(String(f.value)));
      html += '<output class="sheet-agg" data-column-id="' + c.id + '" data-agg="' + f.aggregate + '" style="left:' + th.offsetLeft + 'px;width:' + th.offsetWidth + 'px"'
        + (f.errors ? ' title="' + f.errors + ' cells have formula errors"' : '') + '><span class="sheet-agg__label">' + esc(label) + '</span> <span class="sheet-agg__value">' + esc(v) + '</span>'
        + (f.errors ? ' <span class="sheet-agg__err">⚠ ' + f.errors + '</span>' : '') + '</output>';
    });
    host.innerHTML = '<div class="sheet-footer__track">' + html + '</div>';
    host.firstChild.style.transform = 'translateX(' + (-scroller.scrollLeft) + 'px)';
  }

  // ------------------------------------------------------------------ filter chips (§5.9)
  var OP_TEXT = { contains: 'contains', eq: '=', ne: '≠', lt: '<', gt: '>', empty: 'is empty', before: 'before', after: 'after', between: 'between', checked: 'checked', unchecked: 'unchecked', any: '' };
  function chipText(f) {
    var p = f.split(':'), slug = p[0], op = p[1], val = p.slice(2).join(':');
    var c = COLS.filter(function (x) { return x.slug === slug; })[0];
    var name = c ? c.name : slug;
    if (op === 'any') { return name + ': ' + val.replace(/\\,/g, '\u0000').split(',').map(function (s) { return s.replace(/\u0000/g, ','); }).join(', '); }
    if (op === 'between') { return name + ' between ' + val.replace(',', ' and '); }
    return name + ' ' + OP_TEXT[op] + (val ? ' ' + val : '');
  }
  function renderChips() {
    var host = $('sheet-filter-chips');
    if (!filterActive()) { if (host) { host.parentNode.removeChild(host); } return; }
    if (!host) {
      host = document.createElement('div');
      host.id = 'sheet-filter-chips';
      host.className = 'sheet-filter-chips';
      host.setAttribute('aria-label', 'Active filters');
      scroller.parentNode.insertBefore(host, scroller);
    }
    host.innerHTML = view.f.map(function (f, i) {
      var slug = f.split(':')[0];
      var c = COLS.filter(function (x) { return x.slug === slug; })[0];
      return '<span class="sheet-filter-chip" data-column-id="' + (c ? c.id : '') + '">' + esc(chipText(f))
        + ' <button type="button" class="sheet-filter-chip__x" data-chip="' + i + '" aria-label="Remove filter ' + esc(chipText(f)) + '">✕</button></span>';
    }).join('') + '<button type="button" class="btn btn-link btn-sm p-0" data-action="clear-filter">Clear all</button>';
  }
  document.addEventListener('click', function (e) {
    var x = e.target.closest('.sheet-filter-chip__x');
    if (x) {
      var next = view.f.slice();
      next.splice(parseInt(x.getAttribute('data-chip'), 10), 1);
      setView({ sort: view.sort, f: next, hide: view.hide });
      return;
    }
    if (e.target.closest('[data-action="clear-filter"]')) { setView({ sort: view.sort, f: [], hide: view.hide }); }
  });

  /** Client-side mirror of one filter condition (only for the `≠ filter` tag; filtering itself is server-side). */
  function matches(row) {
    return view.f.every(function (f) {
      var p = f.split(':'), slug = p[0], op = p[1], val = p.slice(2).join(':');
      var c = COLS.filter(function (x) { return x.slug === slug; })[0];
      if (!c) { return true; }
      var v = String(row.cells[c.id] || '');
      switch (op) {
        case 'contains': return v.toLowerCase().indexOf(val.toLowerCase()) >= 0;
        case 'eq': return v !== '' && Number(v) === Number(val);
        case 'ne': return v !== '' && Number(v) !== Number(val);
        case 'lt': return v !== '' && Number(v) < Number(val);
        case 'gt': return v !== '' && Number(v) > Number(val);
        case 'empty': return v.trim() === '';
        case 'before': return v !== '' && v < val;
        case 'after': return v !== '' && v > val;
        case 'between': { var r = val.split(','); return v !== '' && v >= r[0] && v <= r[1]; }
        case 'checked': return v === '1';
        case 'unchecked': return v === '' || v === '0';
        case 'any': return val.replace(/\\,/g, '\u0000').split(',').map(function (s) { return s.replace(/\u0000/g, ',').trim(); }).indexOf(v) >= 0;
        default: return true;
      }
    });
  }
  function sortKey(row) {
    if (!view.sort) { return null; }
    var slug = view.sort.replace(/^-/, '');
    var c = COLS.filter(function (x) { return x.slug === slug; })[0];
    return c ? String(row.cells[c.id] || '') : null;
  }
  /** No-jump rule (§5.9): an edited row that stops matching (or would move under the sort) stays put, tagged. */
  function markMiss(row) {
    var miss = filterActive() && !matches(row);
    if (!miss && view.sort) {
      var k = sortKey(row), desc = view.sort.charAt(0) === '-';
      var prev = rows[row.idx - 1], next = rows[row.idx + 1];
      var cmp = function (a, b) { if (a === b) { return 0; } if (a === '') { return 1; } if (b === '') { return -1; } var na = Number(a), nb = Number(b); if (!isNaN(na) && !isNaN(nb)) { return na < nb ? -1 : 1; } return a.toLowerCase() < b.toLowerCase() ? -1 : 1; };
      if (prev && cmp(sortKey(prev), k) * (desc ? -1 : 1) > 0) { miss = true; }
      if (next && cmp(k, sortKey(next)) * (desc ? -1 : 1) > 0) { miss = true; }
    }
    row.miss = row.miss || miss;
  }

  // ------------------------------------------------------------------ selection
  function norm() { return sel ? { r0: Math.min(sel.r, sel.r2), r1: Math.max(sel.r, sel.r2), c0: sel.rows ? 0 : Math.min(sel.c, sel.c2), c1: sel.rows ? visible.length - 1 : Math.max(sel.c, sel.c2) } : null; }
  function inSelection(r, c) { var n = norm(); return !!n && r >= n.r0 && r <= n.r1 && c >= n.c0 && c <= n.c1; }
  function inRowSel(r) { var n = norm(); return !!n && r >= n.r0 && r <= n.r1; }
  function activeRow() { return sel ? rows[sel.r] : null; }
  function activeCol() { return sel ? visible[sel.c] : null; }
  function tdAt(r, c) {
    var row = rows[r], col = visible[c];
    if (!row || !col || !tbody) { return null; }
    return tbody.querySelector('tr[data-row-id="' + row.id + '"] td[data-column-id="' + col.id + '"]');
  }
  function select(r, c, opts) {
    opts = opts || {};
    if (!count || !visible.length) { return; }
    r = Math.max(0, Math.min(count - 1, r));
    c = Math.max(0, Math.min(visible.length - 1, c));
    if (opts.extend && sel) { sel.r2 = r; sel.c2 = c; sel.rows = !!opts.rows && sel.rows; }
    else { sel = { r: r, c: c, r2: r, c2: c, rows: !!opts.rows }; }
    paintSelection();
    scrollIntoView(opts.extend ? sel.r2 : sel.r, opts.extend ? sel.c2 : sel.c);
    if (!opts.noFocus) { focusActive(); }
    afterSelect();
  }
  function paintSelection() {
    if (!tbody) { return; }
    tbody.querySelectorAll('td.sheet-cell[aria-selected="true"], td.sheet-cell[data-active], th.sheet-gutter[data-active], tr.sheet-row[aria-selected]').forEach(function (el) {
      if (el.tagName === 'TR') { el.removeAttribute('aria-selected'); return; }
      if (el.tagName === 'TD') { el.setAttribute('aria-selected', 'false'); el.setAttribute('tabindex', '-1'); }
      el.removeAttribute('data-active');
    });
    if (grid.tHead) { grid.tHead.querySelectorAll('th[data-active]').forEach(function (th) { th.removeAttribute('data-active'); }); }
    if (!sel) { return; }
    var n = norm();
    for (var r = Math.max(n.r0, renderedRange[0]); r <= Math.min(n.r1, renderedRange[1] - 1); r++) {
      if (!rows[r]) { continue; }
      var tr = tbody.querySelector('tr[data-row-id="' + rows[r].id + '"]');
      if (!tr) { continue; }
      if (sel.rows) { tr.setAttribute('aria-selected', 'true'); tr.querySelector('th.sheet-gutter').setAttribute('data-active', '1'); }
      for (var c = n.c0; c <= n.c1; c++) {
        var td = tr.querySelector('td[data-column-id="' + visible[c].id + '"]');
        if (td) { td.setAttribute('aria-selected', 'true'); }
      }
    }
    var a = tdAt(sel.r, sel.c);
    if (a) { a.setAttribute('data-active', '1'); a.setAttribute('tabindex', '0'); }
    var g = rows[sel.r] && tbody.querySelector('tr[data-row-id="' + rows[sel.r].id + '"] th.sheet-gutter');
    if (g) { g.setAttribute('data-active', '1'); }
    var th = !sel.rows && grid.tHead && grid.tHead.querySelector('th.sheet-col[data-column-id="' + visible[sel.c].id + '"]');
    if (th) { th.setAttribute('data-active', '1'); }
  }
  function focusActive() {
    var a = sel && tdAt(sel.r, sel.c);
    if (a && document.activeElement !== a) { a.focus({ preventScroll: true }); }
  }
  function scrollIntoView(r, c) {
    var h = rowH();
    var headH = grid.tHead ? grid.tHead.offsetHeight : 36;
    var y = r * h;
    if (y < scroller.scrollTop) { scroller.scrollTop = y; }
    else if (y + h > scroller.scrollTop + scroller.clientHeight - headH) { scroller.scrollTop = y + h - scroller.clientHeight + headH; }
    var th = grid.tHead && visible[c] && grid.tHead.querySelector('th.sheet-col[data-column-id="' + visible[c].id + '"]');
    if (th && c > 0) {
      var sticky = (grid.tHead.querySelector('th.sheet-corner') || {}).offsetWidth + ((grid.tHead.querySelector('th.sheet-col') || {}).offsetWidth || 0);
      if (th.offsetLeft - sticky < scroller.scrollLeft) { scroller.scrollLeft = th.offsetLeft - sticky; }
      else if (th.offsetLeft + th.offsetWidth > scroller.scrollLeft + scroller.clientWidth) { scroller.scrollLeft = th.offsetLeft + th.offsetWidth - scroller.clientWidth; }
    }
    renderBody(false);
    paintSelection();
  }
  function afterSelect() {
    updateNamebox();
    updateFx();
    updateToolbar();
    var row = activeRow(), col = activeCol();
    if (window.SheetsShell) { window.SheetsShell.setContext({ row_id: row ? row.id : null, column_id: col && !sel.rows ? col.id : null }); }
    if (cardOpen()) { renderCard(); }
  }

  // ------------------------------------------------------------------ name box + fx (§5.2)
  function updateNamebox() {
    var nb = $('sheet-namebox');
    if (!nb || document.activeElement === nb) { return; }
    nb.setCustomValidity('');
    if (!sel) { nb.value = ''; return; }
    var n = norm();
    var a = letter(sel.c) + (sel.r + 1);
    nb.value = n.r0 === n.r1 && n.c0 === n.c1 ? a : letter(n.c0) + (n.r0 + 1) + ':' + letter(n.c1) + (n.r1 + 1);
  }
  function jumpTo(text) {
    var nb = $('sheet-namebox');
    var t = String(text || '').trim();
    var m = /^([A-Za-z]{1,3})(\d+)?$/.exec(t);
    var c = -1, r = sel ? sel.r : 0;
    if (m) {
      var L = m[1].toUpperCase(), idx = 0;
      for (var i = 0; i < L.length; i++) { idx = idx * 26 + (L.charCodeAt(i) - 64); }
      c = idx - 1;
      if (m[2]) { r = parseInt(m[2], 10) - 1; }
    }
    if (c < 0 || c >= visible.length) {
      var byName = visible.map(function (x) { return x.name.toLowerCase(); }).indexOf(t.toLowerCase());
      if (byName >= 0) { c = byName; m = null; }
    }
    if (c < 0 || c >= visible.length || r < 0 || r >= count) {
      nb.setCustomValidity('No cell ' + t + ' — this view has ' + plural(count, 'row').replace(/^\d+/, count.toLocaleString()));
      nb.reportValidity();
      return;
    }
    nb.setCustomValidity('');
    ensureLoaded(r, 1).then(function () { select(r, c); });
  }
  function updateFx() {
    var wrap = document.querySelector('.sheet-fx-wrap');
    if (!wrap) { return; }
    var input = wrap.querySelector('.sheet-fx-input'), out = wrap.querySelector('.sheet-fx-output'), edit = wrap.querySelector('.sheet-fx-edit');
    var row = activeRow(), col = activeCol();
    if (!row || !col || sel.rows) { input.value = ''; return; }
    var isF = col.formula !== null;
    input.hidden = isF; out.hidden = !isF; edit.hidden = !isF || trashed;
    input.id = isF ? '' : 'sheet-fx'; out.id = isF ? 'sheet-fx' : '';
    if (isF) {
      var err = row.errors[col.id];
      out.innerHTML = (err ? '<span class="sheet-fx-err">⚠ ' + esc(err) + '</span> ' : '') + '<span class="sheet-fx-formula">' + esc(col.formula_display || col.formula) + '</span>';
      edit.setAttribute('data-column-id', String(col.id));
    } else if (document.activeElement !== input) {
      var v = String(row.cells[col.id] || '');
      input.value = col.col_type === 'checkbox' ? (v === '1' ? 'TRUE' : 'FALSE') : v;
      input.readOnly = trashed;
    }
  }

  // ------------------------------------------------------------------ validation + coercion (§5.4, §5.5)
  var CHECK = { 'true': '1', yes: '1', x: '1', '✓': '1', '1': '1', 'false': '0', no: '0', '0': '0', '': '' };
  function isoOk(s) { var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(s); if (!m) { return false; } var d = new Date(Date.UTC(+m[1], +m[2] - 1, +m[3])); return d.getUTCFullYear() === +m[1] && d.getUTCMonth() === +m[2] - 1 && d.getUTCDate() === +m[3]; }
  /** Typed editor input → stored text, or {error}. */
  function coerceTyped(col, raw) {
    var s = String(raw);
    switch (col.col_type) {
      case 'text': return s.length > 10000 ? { error: 'Text is limited to 10,000 characters' } : { value: s };
      case 'number': {
        var t = s.trim().replace(/,(?=\d{3}(\D|$))/g, '');
        if (t === '') { return { value: '' }; }
        return /^[+-]?(\d+(\.\d*)?|\.\d+)$/.test(t) && t.length <= 64 ? { value: t } : { error: 'Expected a number such as -12 or 3.5' };
      }
      case 'date': { var d = s.trim(); return d === '' || isoOk(d) ? { value: d } : { error: 'Expected a date as YYYY-MM-DD' }; }
      case 'checkbox': { var k = s.trim().toLowerCase(); return k in CHECK ? { value: CHECK[k] } : { error: 'Expected TRUE or FALSE' }; }
      default: {
        var lab = s.trim();
        if (lab === '') { return { value: '' }; }
        var hit = (col.options || []).filter(function (o) { return o.label.toLowerCase() === lab.toLowerCase(); })[0];
        return hit ? { value: hit.label } : { error: 'Pick one of the options' };
      }
    }
  }
  /** Pasted text → stored text, or {skip: reason} (§5.5 point 5). */
  function coercePaste(col, raw) {
    var s = String(raw);
    if (col.col_type === 'date') {
      var d = s.trim();
      if (d === '' || isoOk(d)) { return { value: d }; }
      var m = /^(\d{1,2})\/(\d{1,2})\/(\d{4})$/.exec(d);
      if (m) {
        var a = +m[1], b = +m[2];
        var pad = function (n) { return (n < 10 ? '0' : '') + n; };
        if (a > 12 && b <= 12) { var iso = m[3] + '-' + pad(b) + '-' + pad(a); if (isoOk(iso)) { return { value: iso }; } }
        if (b > 12 && a <= 12) { var iso2 = m[3] + '-' + pad(a) + '-' + pad(b); if (isoOk(iso2)) { return { value: iso2 }; } }
      }
      return { skip: 'not a date' };
    }
    var r = coerceTyped(col, col.col_type === 'text' ? s : s.trim());
    if (!r.error) { return r; }
    return { skip: { number: 'not a number', checkbox: 'not yes/no', single_select: 'not an option', text: 'too long' }[col.col_type] };
  }

  // ------------------------------------------------------------------ saving (§5.4): one row update per commit
  var saving = 0;
  var unsaved = {};   // row id -> {cells: {colId: value}, lastError}
  function pendingFor(rowId, colId) { var u = unsaved[rowId]; return u && u.cells.hasOwnProperty(colId) ? { value: u.cells[colId] } : null; }
  function setSaveState() {
    var el = $('sheet-save-state');
    if (!el) { return; }
    var bad = Object.keys(unsaved).length > 0;
    el.textContent = saving > 0 ? 'Saving…' : (bad ? '⚠ Not saved' : 'Saved');
    el.setAttribute('data-state', saving > 0 ? 'saving' : (bad ? 'error' : 'saved'));
    if (bad) { el.title = unsaved[Object.keys(unsaved)[0]].lastError || 'Network error'; } else { el.removeAttribute('title'); }
  }
  window.addEventListener('beforeunload', function (e) {
    if (Object.keys(unsaved).length || saving > 0) { e.preventDefault(); e.returnValue = ''; }
  });
  var rowChains = {};
  function chain(rowId, fn) {
    var p = (rowChains[rowId] || Promise.resolve()).then(fn, fn);
    rowChains[rowId] = p.catch(function () {});
    return p;
  }
  var hasFormulas = COLS.some(function (c) { return c.formula !== null; });
  function refreshErrors(rowIds) {
    if (!hasFormulas || !rowIds.length) { return Promise.resolve(); }
    return api('GET', '/api/grid-rows.php?table_id=' + TABLE.id + '&row_id=' + rowIds.join(',')).then(function (res) {
      if (!res.ok) { return; }
      res.json.data.rows.forEach(function (live) { var r = updateRow(live, res.json.data.errors); if (r) { renderRow(r); } });
      if (sel) { updateFx(); }
    }, function () {});
  }
  /**
   * Commit cells of ONE row with its version (shipped update-row). undoable: push a step. Returns a promise of the row
   * (or null when it conflicted / failed).
   */
  function commitCells(row, cells, opts) {
    opts = opts || {};
    var before = {};
    Object.keys(cells).forEach(function (k) { before[k] = String(row.cells[k] == null ? '' : row.cells[k]); });
    var changed = Object.keys(cells).filter(function (k) { return before[k] !== cells[k]; });
    if (!changed.length) { return Promise.resolve(row); }
    var patch = {};
    changed.forEach(function (k) { patch[k] = cells[k]; });
    // Optimistic display of the typed value (kept on failure with a warn outline).
    unsaved[row.id] = unsaved[row.id] || { cells: {} };
    changed.forEach(function (k) { unsaved[row.id].cells[k] = patch[k]; });
    saving++;
    setSaveState();
    renderRow(row);
    return chain(row.id, function () {
      return api('POST', '/api/update-row.php', { id: row.id, expected_version: row.version, cells: patch }).then(function (res) {
        saving--;
        if (res.ok) {
          changed.forEach(function (k) { if (unsaved[row.id]) { delete unsaved[row.id].cells[k]; } });
          if (unsaved[row.id] && !Object.keys(unsaved[row.id].cells).length) { delete unsaved[row.id]; }
          updateRow(res.json.data.row, null);
          myVersion[row.id] = row.version;
          markMiss(row);
          renderRow(row);
          setSaveState();
          noteEdit(changed.length);
          if (!opts.noUndo) { pushUndo({ changes: changed.map(function (k) { return { rowId: row.id, colId: +k, before: before[k], after: patch[k] }; }) }); }
          loadFooter();
          refreshErrors([row.id]);
          if (sel) { updateFx(); }
          if (cardOpen()) { renderCard(); }
          return row;
        }
        if (res.status === 409 && errCode(res) === 'row.version_conflict') {
          delete unsaved[row.id];
          setSaveState();
          addConflict(row, patch, res.json.row, 'edit');
          return null;
        }
        delete unsaved[row.id];
        setSaveState();
        renderRow(row);
        toast(errMsg(res));
        return null;
      }, function () {
        saving--;
        if (unsaved[row.id]) { unsaved[row.id].lastError = 'Network error — retrying every 10 seconds'; unsaved[row.id].version = row.version; unsaved[row.id].before = before; }
        setSaveState();
        renderRow(row);
        return null;
      });
    });
  }
  function retryUnsaved() {
    Object.keys(unsaved).forEach(function (id) {
      var u = unsaved[id], row = rowById[id];
      if (!row || saving > 0) { return; }
      var cells = Object.assign({}, u.cells);
      delete unsaved[id];
      var prev = u.before || {};
      Object.keys(cells).forEach(function (k) { if (!(k in prev)) { prev[k] = row.cells[k]; } });
      row.cells = Object.assign({}, row.cells, prev);
      commitCells(row, cells);
    });
  }
  setInterval(retryUnsaved, 10000);
  window.addEventListener('online', retryUnsaved);

  // ------------------------------------------------------------------ 409 banners (§5.14)
  var conflicts = [];   // {rowId, mine: {colId: value}, live, kind}
  function addConflict(row, mine, live, kind) {
    row.conflict = true;
    conflicts = conflicts.filter(function (c) { return c.rowId !== row.id; });
    conflicts.push({ rowId: row.id, mine: mine, live: live, kind: kind });
    if (kind === 'edit') { unsaved[row.id] = { cells: Object.assign({}, mine), lastError: 'Changed by someone else' }; }
    renderRow(row);
    renderConflictBanner();
  }
  function describeChange(c) {
    var row = rowById[c.rowId];
    var parts = [];
    COLS.forEach(function (col) {
      if (!c.live || !row) { return; }
      var a = String(row.cells[col.id] || ''), b = String(c.live.cells[col.id] || '');
      if (a !== b && col.formula === null) { parts.push(col.name + ' is now ' + (b === '' ? 'empty' : (col.col_type === 'checkbox' ? (b === '1' ? 'checked' : 'unchecked') : b))); }
    });
    return parts.slice(0, 2).join(', ');
  }
  var reviewIndex = -1;
  function renderConflictBanner() {
    var b = $('sheet-conflict-banner');
    if (!b) { return; }
    if (!conflicts.length) { b.hidden = true; b.innerHTML = ''; b.setAttribute('data-row-id', ''); return; }
    b.hidden = false;
    var one = conflicts.length === 1 || reviewIndex >= 0;
    var c = conflicts[Math.max(0, reviewIndex)];
    var row = rowById[c.rowId];
    var buttons = '<button type="button" class="btn btn-sm btn-outline-secondary" data-conflict="theirs">Use theirs</button> <button type="button" class="btn btn-sm btn-outline-secondary" data-conflict="mine">Keep mine</button>';
    b.setAttribute('data-row-id', one ? String(c.rowId) : '');
    if (one) {
      var what = describeChange(c);
      b.innerHTML = '<span class="sheet-warn-glyph" aria-hidden="true">⚠</span> <span>Row “' + esc(rowName(c.live || row)) + '” changed while you were ' + (c.kind === 'paste' ? 'pasting — that row wasn’t pasted' : 'editing') + (what ? ' — ' + esc(what) : '') + '.</span> ' + buttons;
    } else {
      var pasting = conflicts.every(function (x) { return x.kind === 'paste'; });
      b.innerHTML = '<span class="sheet-warn-glyph" aria-hidden="true">⚠</span> <span>' + conflicts.length + ' rows changed while you were ' + (pasting ? 'pasting — those rows weren’t pasted' : 'editing') + '.</span> <button type="button" class="btn btn-sm btn-outline-secondary" data-conflict="review">Review</button>';
    }
  }
  document.addEventListener('click', function (e) {
    var btn = e.target.closest('#sheet-conflict-banner [data-conflict]');
    if (!btn) { return; }
    var what = btn.getAttribute('data-conflict');
    if (what === 'review') {
      reviewIndex = 0;
      var c0 = conflicts[0], r0 = rowById[c0.rowId];
      if (r0) { select(r0.idx, 0); openDrawer('row'); }
      renderConflictBanner();
      return;
    }
    var c = conflicts[Math.max(0, reviewIndex)];
    var row = rowById[c.rowId];
    conflicts.splice(Math.max(0, reviewIndex), 1);
    if (reviewIndex >= conflicts.length) { reviewIndex = conflicts.length ? 0 : -1; }
    delete unsaved[c.rowId];
    setSaveState();
    if (row) {
      row.conflict = false;
      if (c.live) { updateRow(c.live, null); }
      renderRow(row);
      if (what === 'mine') { commitCells(row, c.mine); } else { refreshErrors([row.id]); }
    }
    renderConflictBanner();
    if (reviewIndex >= 0 && conflicts[reviewIndex]) { var nr = rowById[conflicts[reviewIndex].rowId]; if (nr) { select(nr.idx, 0); } }
  });

  // ------------------------------------------------------------------ undo / redo (§5.6)
  var undoStack = [], redoStack = [];
  var UNDO_DEPTH = (D.limits && D.limits.undo_depth) || 100;
  function pushUndo(step) {
    undoStack.push(step);
    if (undoStack.length > UNDO_DEPTH) { undoStack.shift(); }
    redoStack = [];
    updateToolbar();
  }
  function updateToolbar() {
    var u = $('sheet-undo'), r = $('sheet-redo');
    if (u) { u.disabled = trashed || !undoStack.length; }
    if (r) { r.disabled = trashed || !redoStack.length; }
    var viewBar = document.querySelector('[data-tb="view"]'), rowsBar = document.querySelector('[data-tb="rows"]');
    if (viewBar && rowsBar) {
      var n = sel && sel.rows ? norm().r1 - norm().r0 + 1 : 0;
      viewBar.hidden = n > 0 && !trashed;
      rowsBar.hidden = !(n > 0) || trashed;
      var del = $('sheet-delete-rows');
      if (del && n > 0) { del.textContent = 'Delete ' + plural(n, 'row'); }
    }
    var hb = $('sheet-hidden-btn'), sep = document.querySelector('[data-hidden-sep]');
    var hiddenN = COLS.length - visible.length;
    if (hb) { hb.hidden = hiddenN === 0; hb.textContent = hiddenN + ' hidden'; }
    if (sep) { sep.hidden = hiddenN === 0; }
  }
  function applyStep(step, dir) {
    var byRow = {};
    step.changes.forEach(function (ch) {
      (byRow[ch.rowId] = byRow[ch.rowId] || {})[ch.colId] = dir === 'undo' ? ch.before : ch.after;
    });
    var ids = Object.keys(byRow).filter(function (id) { return rowById[id]; });
    if (!ids.length) { return; }
    var updates = ids.map(function (id) { return { row_id: +id, expected_version: myVersion[id] || rowById[id].version, cells: byRow[id] }; });
    saving++;
    setSaveState();
    api('POST', '/api/batch-update-rows.php', { table_id: TABLE.id, operation: dir, updates: updates }).then(function (res) {
      saving--;
      setSaveState();
      if (!res.ok) { toast(errMsg(res)); return; }
      var d = res.json.data;
      d.rows.forEach(function (live) { var r = updateRow(live, d.errors); if (r) { myVersion[r.id] = r.version; markMiss(r); renderRow(r); } });
      var hidden = [];
      ids.forEach(function (id) {
        var r = rowById[id];
        if (r && filterActive() && !matches(r)) { hidden.push(r); }
      });
      if (d.conflicts.length) {
        var who = rowById[d.conflicts[0].row_id];
        toast('Can’t ' + dir + ' in “' + rowName(d.conflicts[0].row || who) + '” — someone else changed it since.');
        d.conflicts.forEach(function (c) { var r = updateRow(c.row, null); if (r) { renderRow(r); } });
      } else {
        (dir === 'undo' ? redoStack : undoStack).push(step);
        if (hidden.length) { toast((dir === 'undo' ? 'Undid' : 'Redid') + ' edit in “' + rowName(hidden[0]) + '” (hidden by filter).'); }
      }
      updateToolbar();
      loadFooter();
      var first = rowById[ids[0]], ci = colIndex(step.changes[0].colId);
      if (first && first.idx !== undefined) { select(first.idx, Math.max(0, ci)); }
      noteEdit(step.changes.length);
    }, function () { saving--; setSaveState(); (dir === 'undo' ? undoStack : redoStack).push(step); toast('Not saved — you appear to be offline.'); updateToolbar(); });
  }
  function undo() { if (trashed || !undoStack.length) { return; } applyStep(undoStack.pop(), 'undo'); updateToolbar(); }
  function redo() { if (trashed || !redoStack.length) { return; } applyStep(redoStack.pop(), 'redo'); updateToolbar(); }

  // ------------------------------------------------------------------ inline editors (§5.4)
  function startEdit(initial) {
    if (trashed || !sel || sel.rows || editing) { return; }
    var row = activeRow(), col = activeCol();
    if (!row || !col) { return; }
    if (col.formula !== null) { toast('“' + col.name + '” is computed by a formula — use Edit formula to change it.'); return; }
    if (isMobile()) { openCard(); return; }
    if (col.col_type === 'checkbox') { toggleCheckbox(); return; }
    var td = tdAt(sel.r, sel.c);
    if (!td) { return; }
    var current = String(row.cells[col.id] == null ? '' : row.cells[col.id]);
    var wrap = document.createElement('div');
    wrap.className = 'sheet-editor';
    var input = document.createElement(col.col_type === 'text' && current.indexOf('\n') >= 0 ? 'textarea' : 'input');
    input.className = 'sheet-editor__input';
    input.setAttribute('aria-label', col.name);
    input.value = initial !== undefined ? initial : current;
    if (input.tagName === 'INPUT') { input.type = 'text'; input.autocomplete = 'off'; input.spellcheck = col.col_type === 'text'; }
    if (col.col_type === 'number') { input.inputMode = 'decimal'; }
    wrap.appendChild(input);
    var list = null;
    if (col.col_type === 'date') {
      var pick = document.createElement('input');
      pick.type = 'date';
      pick.className = 'sheet-editor__date';
      pick.tabIndex = -1;
      pick.setAttribute('aria-label', 'Pick a date');
      if (isoOk(current)) { pick.value = current; }
      pick.addEventListener('change', function () { input.value = pick.value; input.focus(); });
      var btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'sheet-editor__cal';
      btn.tabIndex = -1;
      btn.setAttribute('aria-label', 'Open calendar');
      btn.textContent = '📅';
      btn.addEventListener('mousedown', function (e) { e.preventDefault(); try { pick.showPicker(); } catch (er) { pick.click(); } });
      wrap.appendChild(btn);
      wrap.appendChild(pick);
    }
    if (col.col_type === 'single_select') {
      list = document.createElement('ul');
      list.className = 'sheet-editor__list';
      list.setAttribute('role', 'listbox');
      list.id = 'sheet-editor-list';
      input.setAttribute('role', 'combobox');
      input.setAttribute('aria-controls', list.id);
      input.setAttribute('aria-expanded', 'true');
      wrap.appendChild(list);
    }
    td.classList.add('is-editing');
    td.appendChild(wrap);
    editing = { row: row, col: col, input: input, td: td, list: list, active: 0, original: current };
    if (list) { renderOptions(); input.addEventListener('input', function () { editing.active = 0; renderOptions(); }); }
    input.addEventListener('input', function () { input.setCustomValidity(''); });
    input.focus();
    if (initial === undefined) { input.select(); } else { input.setSelectionRange(input.value.length, input.value.length); }
  }
  function renderOptions() {
    if (!editing || !editing.list) { return; }
    var q = editing.input.value.trim().toLowerCase();
    var opts = (editing.col.options || []).filter(function (o) { return o.label.toLowerCase().indexOf(q) >= 0; });
    editing.filtered = opts;
    editing.active = Math.min(editing.active, Math.max(0, opts.length - 1));
    editing.list.innerHTML = opts.map(function (o, i) {
      return '<li role="option" id="sheet-opt-' + i + '" aria-selected="' + (i === editing.active ? 'true' : 'false') + '" data-label="' + esc(o.label) + '"><span class="sheet-opt" data-slot="' + o.slot + '">' + esc(o.label) + '</span></li>';
    }).join('') + (opts.length ? '' : '<li class="sheet-muted" aria-disabled="true">No matching option</li>');
    if (opts.length) { editing.input.setAttribute('aria-activedescendant', 'sheet-opt-' + editing.active); }
    editing.list.onmousedown = function (e) {
      var li = e.target.closest('li[data-label]');
      if (li) { e.preventDefault(); editing.input.value = li.getAttribute('data-label'); finishEdit(true, 0, 1); }
    };
  }
  function stopEdit() {
    if (!editing) { return; }
    var td = editing.td;
    // Clear the state BEFORE removing the focused input: its removal fires focusout, which must not re-enter.
    editing = null;
    td.classList.remove('is-editing');
    var w = td.querySelector('.sheet-editor');
    if (w && w.parentNode) { w.parentNode.removeChild(w); }
  }
  /** Commit (or cancel) the open editor, then move by (dr, dc). Invalid input stays in the editor. */
  function finishEdit(commit, dr, dc) {
    if (!editing) { return true; }
    var e = editing;
    if (commit) {
      var raw = e.input.value;
      if (e.col.col_type === 'single_select' && raw.trim() !== '' && e.filtered && e.filtered.length && !(e.col.options || []).some(function (o) { return o.label.toLowerCase() === raw.trim().toLowerCase(); })) {
        raw = e.filtered[e.active].label;
      }
      var r = coerceTyped(e.col, raw);
      if (r.error) {
        e.input.setCustomValidity(r.error);
        e.input.reportValidity();
        return false;
      }
      stopEdit();
      var cells = {};
      cells[e.col.id] = r.value;
      commitCells(e.row, cells);
    } else {
      stopEdit();
      renderRow(e.row);
    }
    if (dr || dc) { select(sel.r + (dr || 0), sel.c + (dc || 0)); } else { focusActive(); }
    return true;
  }
  function toggleCheckbox() {
    var row = activeRow(), col = activeCol();
    if (!row || !col || col.col_type !== 'checkbox' || cellReadonly(col)) { return; }
    var cells = {};
    cells[col.id] = row.cells[col.id] === '1' ? '0' : '1';
    commitCells(row, cells);
  }

  // ------------------------------------------------------------------ add row (§5.1)
  function addRow(openCardAfter) {
    if (trashed || !TABLE) { return; }
    saving++;
    setSaveState();
    api('POST', '/api/create-row.php', { table_id: TABLE.id }).then(function (res) {
      saving--;
      setSaveState();
      if (!res.ok) { toast(errMsg(res)); return; }
      var row = res.json.data.row;
      row.errors = {};
      row.idx = count;
      row.miss = filterActive() && !matches(row);
      rows[count] = row;
      rowById[row.id] = row;
      count++;
      tableTotal++;
      myVersion[row.id] = row.version;
      noteEdit(0);
      refreshErrors([row.id]);
      renderBody(true);
      renderCount();
      select(row.idx, 0);
      if (openCardAfter || isMobile()) { openCard(); }
    }, function () { saving--; setSaveState(); toast('Not saved — you appear to be offline.'); });
  }
  document.addEventListener('click', function (e) {
    if (e.target.closest('[data-action="add-row"]')) { e.preventDefault(); addRow(!!e.target.closest('[data-bb]')); }
  });

  // ------------------------------------------------------------------ copy / cut / paste / clear (§5.5)
  function displayValue(col, v) { v = String(v == null ? '' : v); return col.col_type === 'checkbox' ? (v === '1' ? 'TRUE' : 'FALSE') : v; }
  function tsvField(s) { return /[\t\n\r"]/.test(s) ? '"' + s.replace(/"/g, '""') + '"' : s; }
  function selectionTsv() {
    var n = norm(), out = [];
    for (var r = n.r0; r <= n.r1; r++) {
      var row = rows[r];
      if (!row) { continue; }
      var line = [];
      for (var c = n.c0; c <= n.c1; c++) { line.push(tsvField(displayValue(visible[c], row.cells[visible[c].id]))); }
      out.push(line.join('\t'));
    }
    return out.join('\r\n');
  }
  function parseTsv(text) {
    var out = [], row = [], f = '', q = false;
    text = String(text).replace(/\r\n?/g, '\n');
    if (text.slice(-1) === '\n') { text = text.slice(0, -1); }
    for (var i = 0; i < text.length; i++) {
      var ch = text.charAt(i);
      if (q) {
        if (ch === '"' && text.charAt(i + 1) === '"') { f += '"'; i++; } else if (ch === '"') { q = false; } else { f += ch; }
      } else if (ch === '"' && f === '') { q = true; }
      else if (ch === '\t') { row.push(f); f = ''; }
      else if (ch === '\n') { row.push(f); out.push(row); row = []; f = ''; }
      else { f += ch; }
    }
    row.push(f);
    out.push(row);
    return out;
  }
  function htmlGrid(html) {
    try {
      var doc = new DOMParser().parseFromString(html, 'text/html');
      var t = doc.querySelector('table');
      if (!t) { return null; }
      return Array.prototype.map.call(t.rows, function (tr) { return Array.prototype.map.call(tr.cells, function (td) { return td.textContent.replace(/\s+$/, ''); }); });
    } catch (e) { return null; }
  }
  function gridFocused() { return !!sel && !editing && grid && grid.contains(document.activeElement); }
  document.addEventListener('copy', function (e) {
    if (!gridFocused()) { return; }
    e.preventDefault();
    e.clipboardData.setData('text/plain', selectionTsv());
  });
  document.addEventListener('cut', function (e) {
    if (!gridFocused() || trashed) { return; }
    e.preventDefault();
    e.clipboardData.setData('text/plain', selectionTsv());
    clearSelection('cut');
  });
  document.addEventListener('paste', function (e) {
    if (!gridFocused() || trashed) { return; }
    e.preventDefault();
    var html = e.clipboardData.getData('text/html');
    var matrix = (html && htmlGrid(html)) || parseTsv(e.clipboardData.getData('text/plain'));
    paste(matrix);
  });
  function joinToast(parts) { return parts.filter(Boolean).join(' · '); }
  function paste(matrix) {
    var limit = (D.limits && D.limits.paste_rows) || 1000;
    if (!matrix.length || (matrix.length === 1 && matrix[0].length === 1 && matrix[0][0] === '' )) { return; }
    if (matrix.length > limit) { toast('Paste up to 1,000 rows at a time — use Import CSV for more.'); return; }
    var n = norm(), r0 = n.r0, c0 = n.c0;
    var width = Math.max.apply(null, matrix.map(function (r) { return r.length; }));
    var dropped = Math.max(0, c0 + width - visible.length);
    ensureLoaded(r0, matrix.length).then(function () {
      var updates = [], creates = [], skippedFormula = 0, reasons = {}, sent = 0, changes = [];
      matrix.forEach(function (vals, i) {
        var r = r0 + i, row = r < count ? rows[r] : null, cells = {};
        for (var j = 0; j < vals.length && c0 + j < visible.length; j++) {
          var col = visible[c0 + j];
          if (col.formula !== null) { skippedFormula++; continue; }
          var cv = coercePaste(col, vals[j]);
          if (cv.skip) { reasons[cv.skip] = (reasons[cv.skip] || 0) + 1; continue; }
          cells[col.id] = cv.value;
          sent++;
          if (row) { changes.push({ rowId: row.id, colId: col.id, before: String(row.cells[col.id] == null ? '' : row.cells[col.id]), after: cv.value }); }
        }
        if (!Object.keys(cells).length && row) { return; }
        if (row) { updates.push({ row_id: row.id, expected_version: row.version, cells: cells }); }
        else { creates.push({ cells: cells }); }
      });
      var tail = [skippedFormula ? plural(skippedFormula, 'cell') + ' skipped — formula column' : ''];
      Object.keys(reasons).forEach(function (k) { tail.push(reasons[k] + ' skipped — ' + k); });
      tail.push(dropped ? plural(dropped, 'column') + ' dropped' : '');
      if (!updates.length && !creates.length) { toast(joinToast(['Nothing pasted'].concat(tail))); return; }
      sendBatch('paste', updates, creates, changes, function (d) {
        return joinToast(['Pasted ' + plural(sent, 'cell')].concat(tail).concat([d.revision_before ? 'Version saved first' : '']));
      });
    });
  }
  function clearSelection(op) {
    if (trashed || !sel) { return; }
    var n = norm(), updates = [], changes = [], skipped = 0, cleared = 0;
    for (var r = n.r0; r <= n.r1; r++) {
      var row = rows[r];
      if (!row) { continue; }
      var cells = {};
      for (var c = n.c0; c <= n.c1; c++) {
        var col = visible[c];
        if (col.formula !== null) { skipped++; continue; }
        var before = String(row.cells[col.id] == null ? '' : row.cells[col.id]);
        var empty = col.col_type === 'checkbox' ? '0' : '';
        if (before === empty || (col.col_type === 'checkbox' && before === '')) { continue; }
        cells[col.id] = empty;
        cleared++;
        changes.push({ rowId: row.id, colId: col.id, before: before, after: empty });
      }
      if (Object.keys(cells).length) { updates.push({ row_id: row.id, expected_version: row.version, cells: cells }); }
    }
    var tail = skipped ? plural(skipped, 'cell') + ' skipped — formula column' : '';
    if (!updates.length) { if (tail) { toast(tail); } return; }
    if (updates.length === 1 && changes.length === 1 && !tail) {
      var only = rowById[updates[0].row_id];
      commitCells(only, updates[0].cells);
      return;
    }
    sendBatch(op, updates, [], changes, function (d) {
      return joinToast([(op === 'cut' ? 'Cut ' : 'Cleared ') + plural(cleared, 'cell'), tail, d.revision_before ? 'Version saved first' : '']);
    });
  }
  function sendBatch(op, updates, creates, changes, message) {
    saving++;
    setSaveState();
    api('POST', '/api/batch-update-rows.php', { table_id: TABLE.id, operation: op, updates: updates, creates: creates }).then(function (res) {
      saving--;
      setSaveState();
      if (!res.ok) { toast(errMsg(res)); return; }
      var d = res.json.data;
      if (d.workbook) { setWorkbookVersion(d.workbook.version); }
      var written = {};
      d.rows.forEach(function (live) { written[live.id] = true; var r = updateRow(live, d.errors); if (r) { myVersion[r.id] = r.version; markMiss(r); } });
      d.created.forEach(function (live) {
        live.errors = d.errors[live.id] || {};
        live.idx = count;
        live.miss = filterActive() && !matches(live);
        rows[count] = live; rowById[live.id] = live; myVersion[live.id] = live.version;
        count++; tableTotal++;
      });
      d.conflicts.forEach(function (c) {
        var r = rowById[c.row_id];
        var mine = {};
        updates.forEach(function (u) { if (u.row_id === c.row_id) { mine = u.cells; } });
        if (r) { updateRow(c.row, null); r.conflict = true; conflicts.push({ rowId: r.id, mine: mine, live: c.row, kind: op === 'paste' ? 'paste' : 'edit' }); }
      });
      renderConflictBanner();
      var stepChanges = changes.filter(function (ch) { return written[ch.rowId]; });
      if (stepChanges.length) { pushUndo({ changes: stepChanges }); }
      noteEdit(stepChanges.length + d.created.length);
      renderBody(true);
      renderCount();
      paintSelection();
      loadFooter();
      var undoFn = stepChanges.length ? function () { undo(); } : null;
      toast(message(d), undoFn);
    }, function () { saving--; setSaveState(); toast('Not saved — you appear to be offline.'); });
  }

  // ------------------------------------------------------------------ whole-row delete (§5.5)
  function deleteSelectedRows() {
    if (trashed || !sel || !sel.rows) { return; }
    var n = norm(), list = [];
    for (var r = n.r0; r <= n.r1; r++) { if (rows[r]) { list.push({ row_id: rows[r].id, expected_version: rows[r].version }); } }
    if (!list.length) { return; }
    var go = function () {
      api('POST', '/api/delete-rows.php', { table_id: TABLE.id, rows: list }).then(function (res) {
        if (!res.ok) { toast(errMsg(res)); if (res.status === 409) { reloadView(); } return; }
        var d = res.json.data;
        if (d.workbook) { setWorkbookVersion(d.workbook.version); }
        tableTotal -= d.deleted;
        noteEdit(d.deleted);
        var snapshot = d.rows;
        reloadView().then(function () {
          if (d.deleted === 1) {
            toast('Deleted row “' + rowName(snapshot[0]) + '”.', function () { restoreDeletedRow(snapshot[0]); });
          } else {
            toast('Deleted ' + d.deleted + ' rows' + (d.revision_before ? ' · Version saved first' : '') + '.',
              d.revision_before ? { action: '/admin/history.php', fields: { action: 'restore', wb: WB.id, version: d.revision_before.version, return: 'workbook' } } : null);
          }
        });
      });
    };
    api('POST', '/api/delete-rows.php', { table_id: TABLE.id, rows: list, dry_run: true }).then(function (res) {
      var pending = res.ok ? res.json.data.pending_proposals : 0;
      if (list.length === 1 && !pending) { go(); return; }
      var text = list.length > 1 ? 'Delete ' + list.length + ' rows? A version is saved first.' : 'Delete this row?';
      if (pending) { text += ' Also discards ' + plural(pending, 'pending proposal') + '.'; }
      confirmModal(text, 'Delete', go);
    });
  }
  function restoreDeletedRow(snap) {
    var cells = {};
    COLS.forEach(function (c) { if (c.formula === null && snap.cells[c.id] !== undefined && snap.cells[c.id] !== '') { cells[c.id] = snap.cells[c.id]; } });
    api('POST', '/api/create-row.php', { table_id: TABLE.id, cells: cells }).then(function (res) {
      if (!res.ok) { toast(errMsg(res)); return; }
      tableTotal++;
      reloadView();
    });
  }
  /** The shared confirm modal (layout.php). Its button is shared with shell.js, so the handler is one-shot. */
  function confirmModal(text, label, fn) {
    var m = $('sheet-confirm-modal'), go = $('sheet-confirm-go');
    if (!m || !go || !bs()) { if (window.confirm(text)) { fn(); } return; }
    $('sheet-confirm-text').textContent = text;
    var oldLabel = go.textContent;
    go.textContent = label || 'Confirm';
    function click() { cleanup(); bs().Modal.getOrCreateInstance(m).hide(); fn(); }
    function cleanup() { go.removeEventListener('click', click); m.removeEventListener('hidden.bs.modal', cleanup); go.textContent = oldLabel; }
    go.addEventListener('click', click);
    m.addEventListener('hidden.bs.modal', cleanup);
    bs().Modal.getOrCreateInstance(m).show();
  }

  // ------------------------------------------------------------------ mouse
  var dragging = false;
  function cellPos(td) {
    var tr = td.closest('tr.sheet-row');
    if (!tr) { return null; }
    var row = rowById[tr.getAttribute('data-row-id')];
    var ci = colIndex(+td.getAttribute('data-column-id'));
    return row && ci >= 0 ? { r: row.idx, c: ci } : null;
  }
  if (tbody) {
    tbody.addEventListener('mousedown', function (e) {
      if (e.button !== 0) { return; }
      var card = e.target.closest('.sheet-gutter__card');
      var td = e.target.closest('td.sheet-cell');
      var gut = e.target.closest('th.sheet-gutter');
      if (editing && (!td || td !== editing.td)) { if (!finishEdit(true)) { e.preventDefault(); return; } }
      if (card) {
        e.preventDefault();
        var row = rowById[card.closest('tr').getAttribute('data-row-id')];
        if (row) { select(row.idx, sel ? sel.c : 0); openCard(); }
        return;
      }
      if (gut && gut.closest('tr.sheet-row')) {
        e.preventDefault();
        var rr = rowById[gut.closest('tr').getAttribute('data-row-id')];
        if (!rr) { return; }
        if (e.shiftKey && sel && sel.rows) { select(rr.idx, 0, { extend: true, rows: true }); } else { select(rr.idx, 0, { rows: true }); }
        return;
      }
      if (!td || td.classList.contains('is-editing')) { return; }
      var p = cellPos(td);
      if (!p) { return; }
      e.preventDefault();
      var again = sel && !sel.rows && sel.r === p.r && sel.c === p.c && sel.r === sel.r2 && sel.c === sel.c2;
      if (e.shiftKey && sel) { select(p.r, p.c, { extend: true }); return; }
      if (e.target.classList.contains('sheet-check') && !trashed) { select(p.r, p.c); toggleCheckbox(); return; }
      select(p.r, p.c);
      if (again && isMobile()) { openCard(); return; }
      dragging = true;
    });
    tbody.addEventListener('mouseover', function (e) {
      if (!dragging) { return; }
      var td = e.target.closest('td.sheet-cell');
      var p = td && cellPos(td);
      if (p && (p.r !== sel.r2 || p.c !== sel.c2)) { select(p.r, p.c, { extend: true, noFocus: true }); }
    });
    tbody.addEventListener('dblclick', function (e) {
      if (e.target.closest('td.sheet-cell') && !isMobile()) { startEdit(); }
    });
    tbody.addEventListener('click', function (e) { if (e.target.classList.contains('sheet-check')) { e.preventDefault(); } });
    document.addEventListener('mouseup', function () { if (dragging) { dragging = false; focusActive(); } });
  }
  if (scroller) {
    scroller.addEventListener('scroll', function () {
      renderBody(false);
      var track = document.querySelector('.sheet-footer__track');
      if (track) { track.style.transform = 'translateX(' + (-scroller.scrollLeft) + 'px)'; }
    }, { passive: true });
    window.addEventListener('resize', function () { renderBody(true); syncFooter(); });
  }

  // ------------------------------------------------------------------ keyboard (§5.4, §17)
  function pageRows() { return Math.max(1, Math.floor(scroller.clientHeight / rowH()) - 1); }
  if (grid) {
    grid.addEventListener('keydown', function (e) {
      if (e.target.closest('thead')) { return; }   // header keys live in grid-panels.js
      var mod = e.metaKey || e.ctrlKey;
      if (editing) {
        if (e.target !== editing.input) { return; }
        if (editing.list && (e.key === 'ArrowDown' || e.key === 'ArrowUp')) {
          e.preventDefault();
          editing.active = Math.max(0, Math.min((editing.filtered || []).length - 1, editing.active + (e.key === 'ArrowDown' ? 1 : -1)));
          renderOptions();
          return;
        }
        if (e.key === 'Enter' && e.altKey && editing.col.col_type === 'text') {
          e.preventDefault();
          var inp = editing.input;
          if (inp.tagName === 'INPUT') {
            var ta = document.createElement('textarea');
            ta.className = inp.className;
            ta.value = inp.value.slice(0, inp.selectionStart) + '\n' + inp.value.slice(inp.selectionEnd);
            ta.setAttribute('aria-label', inp.getAttribute('aria-label'));
            inp.parentNode.replaceChild(ta, inp);
            editing.input = ta;
            ta.focus();
            ta.setSelectionRange(ta.value.length, ta.value.length);
          } else {
            var s = inp.selectionStart;
            inp.value = inp.value.slice(0, s) + '\n' + inp.value.slice(inp.selectionEnd);
            inp.setSelectionRange(s + 1, s + 1);
          }
          return;
        }
        if (e.key === 'Enter') { e.preventDefault(); finishEdit(true, e.shiftKey ? -1 : 1, 0); return; }
        if (e.key === 'Tab') { e.preventDefault(); finishEdit(true, 0, e.shiftKey ? -1 : 1); return; }
        if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); finishEdit(false); return; }
        return;
      }
      if (!sel) { return; }
      var k = e.key;
      if (mod && !e.altKey && (k === 'z' || k === 'Z')) { e.preventDefault(); if (e.shiftKey) { redo(); } else { undo(); } return; }
      if (e.ctrlKey && !e.metaKey && (k === 'y' || k === 'Y')) { e.preventDefault(); redo(); return; }
      if (mod && k === 'Enter') { e.preventDefault(); addRow(false); return; }
      if (mod && (k === 'ArrowUp' || k === 'ArrowDown')) {
        e.preventDefault();
        var target = k === 'ArrowUp' ? 0 : count - 1;
        ensureLoaded(target, 1).then(function () { select(target, sel.c, { extend: e.shiftKey }); });
        return;
      }
      var moves = { ArrowUp: [-1, 0], ArrowDown: [1, 0], ArrowLeft: [0, -1], ArrowRight: [0, 1] };
      if (moves[k] && !mod) {
        e.preventDefault();
        var base = e.shiftKey ? { r: sel.r2, c: sel.c2 } : { r: sel.r, c: sel.c };
        var nr = base.r + moves[k][0], nc = base.c + moves[k][1];
        if (rows[Math.max(0, Math.min(count - 1, nr))]) { select(nr, nc, { extend: e.shiftKey }); }
        else { ensureLoaded(Math.max(0, nr), 1).then(function () { select(nr, nc, { extend: e.shiftKey }); }); }
        return;
      }
      if (k === 'Tab') { e.preventDefault(); select(sel.r, sel.c + (e.shiftKey ? -1 : 1)); return; }
      if (k === 'Home') { e.preventDefault(); select(sel.r, 0, { extend: e.shiftKey }); return; }
      if (k === 'End') { e.preventDefault(); select(sel.r, visible.length - 1, { extend: e.shiftKey }); return; }
      if (k === 'PageDown' || k === 'PageUp') {
        e.preventDefault();
        var to = Math.max(0, Math.min(count - 1, sel.r + (k === 'PageDown' ? 1 : -1) * pageRows()));
        ensureLoaded(to, 1).then(function () { select(to, sel.c, { extend: e.shiftKey }); });
        return;
      }
      if (k === 'Escape' && sel.rows) { e.preventDefault(); select(sel.r, 0); return; }
      if (trashed) { return; }
      if (k === 'Enter' && e.shiftKey) { e.preventDefault(); openCard(); return; }
      if (k === 'Enter' || k === 'F2') { e.preventDefault(); startEdit(); return; }
      if (k === ' ' && activeCol() && activeCol().col_type === 'checkbox') { e.preventDefault(); toggleCheckbox(); return; }
      if (k === 'Delete' || k === 'Backspace') {
        e.preventDefault();
        if (sel.rows) { deleteSelectedRows(); } else { clearSelection('clear'); }
        return;
      }
      if (k.length === 1 && !mod && !e.altKey && !sel.rows) {
        var col = activeCol();
        if (col && col.formula === null && col.col_type !== 'checkbox') { e.preventDefault(); startEdit(k); }
      }
    });
    grid.addEventListener('focusout', function (e) {
      if (editing && e.target === editing.input && !grid.contains(e.relatedTarget) && !(e.relatedTarget && e.relatedTarget.closest && e.relatedTarget.closest('#cmdk-modal'))) {
        finishEdit(true);
      }
    });
  }
  // ⌘K while editing commits the edit first (§15); shell.js opens the palette.
  document.addEventListener('keydown', function (e) {
    if ((e.metaKey || e.ctrlKey) && (e.key === 'k' || e.key === 'K') && editing) { finishEdit(true); }
  }, true);

  // Toolbar buttons
  function on(id, ev, fn) { var el = $(id); if (el) { el.addEventListener(ev, fn); } }
  on('sheet-undo', 'click', undo);
  on('sheet-redo', 'click', redo);
  on('sheet-delete-rows', 'click', deleteSelectedRows);
  on('sheet-delete-cancel', 'click', function () { if (sel) { select(sel.r, 0); } });
  on('sheet-namebox', 'keydown', function (e) {
    if (e.key === 'Enter') { e.preventDefault(); jumpTo(e.target.value); }
    if (e.key === 'Escape') { e.preventDefault(); updateNamebox(); focusActive(); }
  });
  on('sheet-namebox', 'focus', function (e) { e.target.select(); });
  on('sheet-namebox', 'input', function (e) { e.target.setCustomValidity(''); });
  var fxInput = document.querySelector('.sheet-fx-input');
  if (fxInput) {
    fxInput.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') { e.preventDefault(); fxInput.blur(); updateFx(); focusActive(); return; }
      if (e.key !== 'Enter') { return; }
      e.preventDefault();
      var row = activeRow(), col = activeCol();
      if (!row || !col || cellReadonly(col)) { return; }
      var r = coerceTyped(col, fxInput.value);
      if (r.error) { fxInput.setCustomValidity(r.error); fxInput.reportValidity(); return; }
      fxInput.setCustomValidity('');
      var cells = {};
      cells[col.id] = r.value;
      commitCells(row, cells);
      focusActive();
    });
    fxInput.addEventListener('input', function () { fxInput.setCustomValidity(''); });
  }

  // ------------------------------------------------------------------ record card (Row tab, §5.12)
  var drawerEl = $('sheet-drawer');
  function cardOpen() { return !!drawerEl && drawerEl.classList.contains('show') && drawerEl.getAttribute('data-drawer-tab') === 'row'; }
  function openDrawer(tab) {
    if (!drawerEl || !bs()) { return; }
    if (window.SheetsPanels && window.SheetsPanels.showTab) { window.SheetsPanels.showTab(tab); }
    bs().Offcanvas.getOrCreateInstance(drawerEl).show();
    if (tab === 'row') { renderCard(); }
  }
  function openCard() { if (activeRow()) { openDrawer('row'); } }
  function renderCard() {
    var panel = $('sheet-drawer-panel-row');
    if (REVIEW) { renderReviewCard(panel); return; }
    var row = activeRow();
    if (!panel || !row) { return; }
    var n = row.idx + 1;
    var h = '<form id="sheet-row-card" class="sheet-row-card" data-row-id="' + row.id + '" data-row-version="' + row.version + '" novalidate>'
      + '<header class="sheet-row-card__head"><h3 class="sheet-row-card__name">' + esc(rowName(row)) + '</h3><p class="sheet-muted mb-0">Row ' + n + ' of ' + count.toLocaleString() + (row.miss ? ' · ≠ filter' : '') + '</p></header>';
    COLS.forEach(function (c) {
      var v = String(row.cells[c.id] == null ? '' : row.cells[c.id]);
      var id = 'card-f-' + c.id;
      var hidden = view.hide.indexOf(c.slug) >= 0;
      h += '<div class="sheet-row-card__field" data-column-id="' + c.id + '"><label class="form-label" for="' + id + '">' + esc(c.name)
        + (hidden ? ' <span class="sheet-muted sheet-row-card__hidden">hidden in your view</span>' : '') + '</label>';
      var ro = cellReadonly(c);
      if (c.formula !== null) {
        var err = row.errors[c.id];
        h += '<output id="' + id + '" class="sheet-row-card__ro">' + (err ? '<span class="sheet-fx-err">⚠ ' + esc(err) + '</span>' : (c.col_type === 'number' ? esc(fmtNumber(v)) : esc(displayValue(c, v)))) + '</output>'
          + '<p class="sheet-muted sheet-row-card__formula">' + esc(c.formula_display || c.formula) + '</p>';
      } else if (c.col_type === 'text') {
        h += '<textarea id="' + id + '" class="form-control form-control-sm" rows="' + Math.min(10, Math.max(1, v.split('\n').length)) + '"' + (ro ? ' readonly' : '') + '>' + esc(v) + '</textarea>';
      } else if (c.col_type === 'checkbox') {
        h += '<div class="form-check form-switch"><input type="checkbox" role="switch" class="form-check-input" id="' + id + '"' + (v === '1' ? ' checked' : '') + (ro ? ' disabled' : '') + '></div>';
      } else if (c.col_type === 'single_select') {
        h += '<div class="sheet-chip-radios" role="radiogroup" aria-label="' + esc(c.name) + '">'
          + '<label class="sheet-chip-radio"><input type="radio" name="' + id + '" value=""' + (v === '' ? ' checked' : '') + (ro ? ' disabled' : '') + '> <span class="sheet-muted">None</span></label>'
          + (c.options || []).map(function (o) {
            return '<label class="sheet-chip-radio"><input type="radio" name="' + id + '" value="' + esc(o.label) + '"' + (o.label === v ? ' checked' : '') + (ro ? ' disabled' : '') + '> <span class="sheet-opt" data-slot="' + o.slot + '">' + esc(o.label) + '</span></label>';
          }).join('') + '</div>';
      } else {
        h += '<input id="' + id + '" class="form-control form-control-sm' + (c.col_type === 'number' ? ' text-end' : '') + '" value="' + esc(v) + '"' + (c.col_type === 'date' ? ' placeholder="YYYY-MM-DD"' : '') + (c.col_type === 'number' ? ' inputmode="decimal"' : '') + (ro ? ' readonly' : '') + '>';
        if (c.col_type === 'date' && !ro) { h += '<input type="date" class="form-control form-control-sm mt-1 sheet-row-card__date" aria-label="Pick a date for ' + esc(c.name) + '" value="' + (isoOk(v) ? v : '') + '">'; }
      }
      h += '<div class="invalid-feedback" data-field-error></div></div>';
    });
    h += '<footer class="sheet-row-card__foot"><button type="button" class="btn btn-sm btn-outline-secondary" data-card="prev" aria-label="Previous row" aria-keyshortcuts="Alt+ArrowUp"' + (row.idx === 0 ? ' disabled' : '') + '>‹</button>'
      + '<button type="button" class="btn btn-sm btn-outline-secondary" data-card="next" aria-label="Next row" aria-keyshortcuts="Alt+ArrowDown"' + (row.idx >= count - 1 ? ' disabled' : '') + '>›</button>'
      + (trashed ? '' : '<button type="button" class="btn btn-link btn-sm sheet-danger-link ms-auto" data-card="delete">Delete row</button>') + '</footer></form>';
    var focused = document.activeElement && panel.contains(document.activeElement) ? document.activeElement.id || document.activeElement.name : null;
    panel.innerHTML = h;
    if (focused) { var f = document.getElementById(focused) || panel.querySelector('[name="' + focused + '"]'); if (f) { f.focus(); } }
  }
  function cardCommit(field) {
    var row = activeRow();
    if (!row || trashed) { return; }
    var colId = +field.closest('[data-column-id]').getAttribute('data-column-id');
    var col = colById[colId];
    if (!col || col.formula !== null) { return; }
    var raw;
    if (col.col_type === 'checkbox') { raw = field.checked ? '1' : '0'; }
    else if (col.col_type === 'single_select') { var ch = field.closest('[role="radiogroup"]').querySelector('input:checked'); raw = ch ? ch.value : ''; }
    else { raw = field.value; }
    var r = col.col_type === 'checkbox' ? { value: raw } : coerceTyped(col, raw);
    var err = field.closest('.sheet-row-card__field').querySelector('[data-field-error]');
    if (r.error) { field.classList.add('is-invalid'); err.textContent = r.error; return; }
    field.classList.remove('is-invalid');
    err.textContent = '';
    var cells = {};
    cells[colId] = r.value;
    commitCells(row, cells).then(function () { renderRow(row); });
  }
  if (drawerEl) {
    drawerEl.addEventListener('change', function (e) {
      var f = e.target;
      if (!f.closest('#sheet-row-card')) { return; }
      if (f.closest('[data-review]')) {
        if (f.classList.contains('sheet-row-card__date')) { f.closest('.sheet-row-card__field').querySelector('input:not([type=date])').value = f.value; }
        return;
      }
      if (f.classList.contains('sheet-row-card__date')) { var t = f.closest('.sheet-row-card__field').querySelector('input:not([type=date])'); t.value = f.value; cardCommit(t); return; }
      if (f.type === 'checkbox' || f.type === 'radio') { cardCommit(f); }
    });
    drawerEl.addEventListener('focusout', function (e) {
      var f = e.target;
      if (f.closest && f.closest('#sheet-row-card') && !f.closest('[data-review]') && (f.tagName === 'TEXTAREA' || (f.tagName === 'INPUT' && f.type !== 'checkbox' && f.type !== 'radio' && f.type !== 'date'))) { cardCommit(f); }
    });
    drawerEl.addEventListener('keydown', function (e) {
      var f = e.target;
      if (!f.closest || !f.closest('#sheet-row-card')) { return; }
      if (f.closest('[data-review]')) {
        if (e.key === 'Enter' && f.tagName === 'INPUT' && f.type !== 'checkbox' && f.type !== 'radio') { e.preventDefault(); }
        if (e.key === 'Enter' && (e.metaKey || e.ctrlKey)) { e.preventDefault(); saveAccept(); }
        return;
      }
      if (e.altKey && (e.key === 'ArrowUp' || e.key === 'ArrowDown')) { e.preventDefault(); stepCard(e.key === 'ArrowUp' ? -1 : 1); return; }
      if (e.key === 'Enter' && f.tagName === 'INPUT' && f.type !== 'checkbox') { e.preventDefault(); cardCommit(f); }
      if (e.key === 'Enter' && f.tagName === 'TEXTAREA' && (e.metaKey || e.ctrlKey)) { e.preventDefault(); cardCommit(f); }
    });
    drawerEl.addEventListener('click', function (e) {
      var b = e.target.closest('[data-card]');
      if (!b) { return; }
      var what = b.getAttribute('data-card');
      if (what === 'save-accept') { saveAccept(); return; }
      if (what === 'discard') { discardReview(); return; }
      if (what === 'prev') { stepCard(-1); }
      if (what === 'next') { stepCard(1); }
      if (what === 'delete') { var row = activeRow(); if (row) { select(row.idx, 0, { rows: true, noFocus: true }); deleteSelectedRows(); } }
    });
    drawerEl.addEventListener('hidden.bs.offcanvas', function () { focusActive(); });
  }
  // ------------------------------------------------------------------ Edit & Accept (§5.12, §9.3)
  // `?proposal={id}`: the card opens prefilled with the proposal's values as an UNSAVED draft. Nothing commits field by
  // field; `Save & Accept` sends the card's values (those that differ from the live row; the proposal's own when none
  // do) to proposals.php action=accept with the live row version, as one Edit & Accept. `Discard` returns to Proposals
  // without deciding anything. The draft ignores grid selection changes. No marker is ever put on grid cells (§9.2).
  var REVIEW = D.review || null;
  function reviewFieldHtml(c, v, base, proposed, liveRow) {
    var id = 'card-f-' + c.id;
    var hidden = view.hide.indexOf(c.slug) >= 0;
    var h = '<div class="sheet-row-card__field" data-column-id="' + c.id + '"' + (proposed ? ' data-proposed="1"' : '') + '><label class="form-label" for="' + id + '">' + esc(c.name)
      + (hidden ? ' <span class="sheet-muted sheet-row-card__hidden">hidden in your view</span>' : '')
      + (proposed ? ' <span class="sheet-muted sheet-row-card__proposed">proposed</span>' : '') + '</label>';
    if (c.formula !== null) {
      var err = liveRow && liveRow.errors ? liveRow.errors[c.id] : null;
      h += '<output id="' + id + '" class="sheet-row-card__ro">' + (liveRow ? (err ? '<span class="sheet-fx-err">⚠ ' + esc(err) + '</span>' : esc(c.col_type === 'number' ? fmtNumber(base) : displayValue(c, base))) : '<span class="sheet-muted">Computed when saved</span>') + '</output>'
        + '<p class="sheet-muted sheet-row-card__formula">' + esc(c.formula_display || c.formula) + '</p>';
    } else if (c.col_type === 'text') {
      h += '<textarea id="' + id + '" class="form-control form-control-sm" rows="' + Math.min(10, Math.max(1, v.split('\n').length)) + '">' + esc(v) + '</textarea>';
    } else if (c.col_type === 'checkbox') {
      h += '<div class="form-check form-switch"><input type="checkbox" role="switch" class="form-check-input" id="' + id + '"' + (v === '1' ? ' checked' : '') + '></div>';
    } else if (c.col_type === 'single_select') {
      h += '<div class="sheet-chip-radios" role="radiogroup" aria-label="' + esc(c.name) + '">'
        + '<label class="sheet-chip-radio"><input type="radio" name="' + id + '" value=""' + (v === '' ? ' checked' : '') + '> <span class="sheet-muted">None</span></label>'
        + (c.options || []).map(function (o) {
          return '<label class="sheet-chip-radio"><input type="radio" name="' + id + '" value="' + esc(o.label) + '"' + (o.label === v ? ' checked' : '') + '> <span class="sheet-opt" data-slot="' + o.slot + '">' + esc(o.label) + '</span></label>';
        }).join('') + '</div>';
    } else {
      h += '<input id="' + id + '" class="form-control form-control-sm' + (c.col_type === 'number' ? ' text-end' : '') + '" value="' + esc(v) + '"' + (c.col_type === 'date' ? ' placeholder="YYYY-MM-DD"' : '') + (c.col_type === 'number' ? ' inputmode="decimal"' : '') + '>';
      if (c.col_type === 'date') { h += '<input type="date" class="form-control form-control-sm mt-1 sheet-row-card__date" aria-label="Pick a date for ' + esc(c.name) + '" value="' + (isoOk(v) ? v : '') + '">'; }
    }
    return h + '<div class="invalid-feedback" data-field-error></div></div>';
  }
  function renderReviewCard(panel) {
    if (!panel || panel.querySelector('#sheet-row-card[data-review]')) { return; }
    var live = REVIEW.row;
    var name = live ? (function () { var first = COLS[0]; var v = first ? String(live.cells[first.id] == null ? '' : live.cells[first.id]) : ''; return v.trim() === '' ? '(blank)' : v; })() : 'New row';
    var h = '<form id="sheet-row-card" class="sheet-row-card sheet-row-card--review" data-row-id="' + (live ? live.id : '') + '" data-row-version="' + (live ? live.version : '') + '" data-review="' + REVIEW.id + '" novalidate>'
      + '<div id="sheet-review-banner" class="sheet-review-banner" role="status" data-proposal-id="' + REVIEW.id + '">Reviewing ' + esc(REVIEW.agent) + '’s proposal — <strong>Save &amp; Accept</strong> keeps your edits; '
      + '<button type="button" class="btn btn-link btn-sm sheet-review-banner__discard" data-card="discard"><strong>Discard</strong></button> returns it to Proposals.</div>'
      + (REVIEW.stale && REVIEW.stale.length ? '<p class="sheet-review-stale" data-stale-line><span aria-hidden="true">▲</span> ' + esc(REVIEW.stale.join(' · ')) + '</p>' : '')
      + '<header class="sheet-row-card__head"><h3 class="sheet-row-card__name">' + esc(name) + '</h3><p class="sheet-muted mb-0">' + esc(REVIEW.label) + ' · unsaved draft</p></header>';
    COLS.forEach(function (c) {
      var base = live ? String(live.cells[c.id] == null ? '' : live.cells[c.id]) : '';
      var proposed = REVIEW.cells.hasOwnProperty(String(c.id)) && c.formula === null;
      h += reviewFieldHtml(c, proposed ? String(REVIEW.cells[String(c.id)]) : base, base, proposed, live);
    });
    h += '<p class="sheet-review-error" role="alert" data-review-error hidden></p>'
      + '<footer class="sheet-row-card__foot"><button type="button" class="btn btn-sm btn-primary" data-card="save-accept" aria-keyshortcuts="Control+Enter Meta+Enter">Save &amp; Accept</button>'
      + '<button type="button" class="btn btn-link btn-sm" data-card="discard">Discard</button></footer></form>';
    panel.innerHTML = h;
    var first = panel.querySelector('[data-proposed] textarea, [data-proposed] input');
    if (first) { first.focus(); }
  }
  function reviewValues(form) {
    var out = {}, bad = false;
    COLS.forEach(function (c) {
      if (c.formula !== null) { return; }
      var box = form.querySelector('.sheet-row-card__field[data-column-id="' + c.id + '"]');
      if (!box) { return; }
      var raw;
      if (c.col_type === 'checkbox') { raw = box.querySelector('input[type=checkbox]').checked ? '1' : '0'; }
      else if (c.col_type === 'single_select') { var ch = box.querySelector('input:checked'); raw = ch ? ch.value : ''; }
      else { raw = box.querySelector('textarea, input:not([type=date])').value; }
      var r = c.col_type === 'checkbox' ? { value: raw } : coerceTyped(c, raw);
      var field = box.querySelector('textarea, input:not([type=date]):not([type=radio])');
      var err = box.querySelector('[data-field-error]');
      if (r.error) { bad = true; if (field) { field.classList.add('is-invalid'); } err.textContent = r.error; return; }
      if (field) { field.classList.remove('is-invalid'); }
      err.textContent = '';
      out[c.id] = r.value;
    });
    return bad ? null : out;
  }
  function saveAccept() {
    var form = document.querySelector('#sheet-row-card[data-review]');
    if (!form || form.getAttribute('aria-busy') === 'true') { return; }
    var values = reviewValues(form);
    var errEl = form.querySelector('[data-review-error]');
    if (!values) { return; }
    var live = REVIEW.row, cells = {}, n = 0;
    Object.keys(values).forEach(function (k) {
      var c = colById[k];
      var before = live ? String(live.cells[k] == null ? '' : live.cells[k]) : '';
      var norm = function (v) { return c && c.col_type === 'checkbox' ? (v === '1' ? '1' : '0') : v; };
      if (live ? norm(values[k]) !== norm(before) : values[k] !== '' && !(c && c.col_type === 'checkbox' && values[k] === '0')) { cells[k] = values[k]; n++; }
    });
    if (!n) { cells = REVIEW.cells; }
    var body = new URLSearchParams();
    body.set('action', 'accept');
    body.set('id', String(REVIEW.id));
    body.set('cells_json', JSON.stringify(cells));
    if (live) { body.set('expected_version', String(live.version)); }
    body.set('csrf_token', csrf());
    form.setAttribute('aria-busy', 'true');
    errEl.hidden = true;
    fetch('/admin/proposals.php', { method: 'POST', credentials: 'same-origin', body: body, headers: { Accept: 'application/json', 'X-CSRF-Token': csrf() } })
      .then(function (r) { return r.json().catch(function () { return {}; }).then(function (j) { return { ok: r.ok && j && j.success === true, status: r.status, json: j || {} }; }); },
        function () { return { ok: false, status: 0, json: { error: 'Not saved — you appear to be offline.' } }; })
      .then(function (res) {
        form.removeAttribute('aria-busy');
        if (!res.ok) {
          var code = res.json.code || '';
          errEl.textContent = code === 'row.version_conflict' ? 'This row changed while you were reviewing. Discard and open the proposal again to see the latest values.'
            : code === 'proposal.not_pending' ? 'This proposal was already decided. Discard returns to Proposals.' : (res.json.error || 'Something went wrong.');
          errEl.hidden = false;
          return;
        }
        REVIEW = null;
        toastAfterReload(res.json.summary + '.');
        window.location.href = '/admin/workbook.php?id=' + WB.id + '&row=' + res.json.row.id;
      });
  }
  function discardReview() {
    if (!REVIEW) { return; }
    var back = REVIEW.back;
    REVIEW = null;
    window.location.href = back;
  }

  function stepCard(d) {
    if (!sel) { return; }
    var to = Math.max(0, Math.min(count - 1, sel.r + d));
    ensureLoaded(to, 1).then(function () { select(to, sel.c, { noFocus: true }); renderCard(); });
  }

  // ------------------------------------------------------------------ lease + session end (§5.13, §8.1 item 1)
  var lastEdit = 0, editedThisSession = false, leaseTried = false, holdLease = false, idleTimer = null, heartbeat = null;
  function noteEdit() {
    lastEdit = Date.now();
    editedThisSession = true;
    if (!leaseTried) {
      leaseTried = true;
      var other = D.lease && D.lease.active && D.lease.locked_by !== userId;
      if (!other) {
        api('POST', '/api/acquire-workbook-lease.php', { workbook_id: WB.id }).then(function (res) { holdLease = res.ok; }, function () {});
      }
    }
    clearTimeout(idleTimer);
    idleTimer = setTimeout(endSession, 5 * 60 * 1000);
  }
  heartbeat = setInterval(function () {
    if (holdLease && Date.now() - lastEdit < 60000) {
      api('POST', '/api/renew-workbook-lease.php', { workbook_id: WB.id }).then(function (res) { holdLease = res.ok; }, function () {});
    }
  }, 60000);
  function endSession() {
    if (!editedThisSession || trashed) { return; }
    editedThisSession = false;
    leaseTried = false;
    holdLease = false;
    api('POST', '/api/end-edit-session.php', { workbook_id: WB.id }).then(function (res) {
      if (res.ok && res.json.data.workbook) { setWorkbookVersion(res.json.data.workbook.version); }
    }, function () {});
  }
  window.addEventListener('pagehide', function () {
    if (!editedThisSession || trashed || !navigator.sendBeacon) { return; }
    var body = new URLSearchParams();
    body.set('workbook_id', String(WB.id));
    body.set('csrf_token', csrf());
    navigator.sendBeacon('/api/end-edit-session.php', body);
    editedThisSession = false;
  });
  // The lease line is shown only to OTHER users while the holder's lease is unexpired (§5.13). Polled every 60s.
  function pollLease() {
    api('GET', '/api/get-workbook.php?id=' + WB.id + (trashed ? '&include_trashed=1' : '')).then(function (res) {
      if (!res.ok) { return; }
      var w = res.json.data.workbook, el = $('sheet-lease-line');
      D.lease = w.lease;
      if (!el) { return; }
      var who = w.lease && w.lease.active && w.lease.locked_by !== userId ? (D.people[w.lease.locked_by] || 'Someone') : null;
      el.hidden = !who;
      el.textContent = who ? who + ' is editing' : '';
    }, function () {});
  }
  setInterval(pollLease, 60000);

  // ------------------------------------------------------------------ title inline edit (§5.1, §4.2)
  function setWorkbookVersion(v) {
    if (!v || v === WB.version) { return; }
    WB.version = v;
    section.setAttribute('data-version', String(v));
    if (window.SheetsShell) { window.SheetsShell.setContext({ workbook_version: v }); }
  }
  var titleEl = $('sheet-title'), titleForm = $('sheet-title-form'), titleInput = $('sheet-title-input');
  function editTitle() {
    if (!titleForm || trashed) { return; }
    titleInput.value = WB.title;
    titleEl.hidden = true;
    titleForm.hidden = false;
    titleInput.focus();
    titleInput.select();
  }
  function closeTitle() { if (titleForm) { titleForm.hidden = true; titleEl.hidden = false; } }
  function saveTitle(thenGrid) {
    var t = titleInput.value.trim();
    if (t === '' || t === WB.title) { closeTitle(); if (thenGrid) { select(0, 0); } return; }
    api('POST', '/api/update-workbook.php', { id: WB.id, title: t, expected_version: WB.version }).then(function (res) {
      if (res.ok) {
        WB.title = res.json.data.workbook.title;
        titleEl.textContent = WB.title;
        document.title = WB.title + ' · Sheets';
        setWorkbookVersion(res.json.data.workbook.version);
        closeTitle();
        if (thenGrid) { select(0, 0); }
      } else if (res.status === 409 && errCode(res) === 'workbook.version_conflict') {
        closeTitle();
        structureConflict(res);
      } else {
        titleInput.setCustomValidity(errMsg(res));
        titleInput.reportValidity();
      }
    });
  }
  if (titleEl && titleForm && !trashed) {
    titleEl.tabIndex = 0;
    titleEl.setAttribute('title', 'Rename (F2)');
    titleEl.setAttribute('aria-keyshortcuts', 'F2');
    titleEl.addEventListener('click', editTitle);
    titleEl.addEventListener('keydown', function (e) { if (e.key === 'F2' || e.key === 'Enter') { e.preventDefault(); editTitle(); } });
    titleForm.addEventListener('submit', function (e) { e.preventDefault(); saveTitle(titleInput.getAttribute('data-new') === '1'); });
    titleInput.addEventListener('input', function () { titleInput.setCustomValidity(''); });
    titleInput.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') { e.preventDefault(); closeTitle(); titleEl.focus(); }
      if (e.key === 'Tab' && !e.shiftKey) { e.preventDefault(); saveTitle(true); }
    });
    titleInput.addEventListener('blur', function () { if (!titleForm.hidden) { saveTitle(false); } });
  }

  // ------------------------------------------------------------------ structure 409 banner (§5.14)
  function structureConflict(res) {
    var b = $('sheet-structure-banner');
    if (!b) { return; }
    var live = res.json.workbook || {};
    api('GET', '/api/list-workbook-revisions.php?workbook_id=' + WB.id + '&limit=1').then(function (r) {
      var rev = r.ok && r.json.data.revisions && r.json.data.revisions[0];
      var who = live.updated_by_user_id === userId ? 'You' : (D.people[live.updated_by_user_id] || 'Someone');
      var what = rev ? rev.change_summary.charAt(0).toLowerCase() + rev.change_summary.slice(1) : 'changed the structure';
      var when = rev ? agoText(rev.created_at) : '';
      b.innerHTML = '<span class="sheet-warn-glyph" aria-hidden="true">⚠</span> <span>This table’s columns changed — ' + esc(who) + ' ' + esc(what) + (when ? ', ' + esc(when) : '') + '.</span> <button type="button" class="btn btn-sm btn-outline-secondary" data-action="reload-table">Reload table</button>';
      b.hidden = false;
    }, function () {});
  }
  function agoText(iso) {
    var t = Date.parse(iso);
    if (isNaN(t)) { return ''; }
    var d = Math.max(0, (Date.now() - t) / 1000);
    return d < 60 ? 'just now' : d < 3600 ? Math.floor(d / 60) + ' min ago' : d < 86400 ? Math.floor(d / 3600) + ' h ago' : Math.floor(d / 86400) + ' d ago';
  }
  document.addEventListener('click', function (e) { if (e.target.closest('[data-action="reload-table"]')) { reloadPage(); } });
  /** Reload keeping the personal view (unsaved edits are retried first by beforeunload's prompt). */
  function reloadPage(extra) { window.location.href = pageUrl(extra || ''); }

  // ------------------------------------------------------------------ boot
  function boot() {
    takeReloadToast();
    if (!TABLE || !grid) { return; }
    // A missing/unknown `t`, or a stored personal view with no view in the URL: rewrite the URL (§1, §5.9).
    var urlHasView = /[?&](sort|f|hide)=/.test(location.search);
    if (!urlHasView) {
      var stored = null;
      try { stored = JSON.parse(localStorage.getItem(viewKey) || 'null'); } catch (e) { stored = null; }
      if (stored && (stored.sort || (stored.f && stored.f.length) || (stored.hide && stored.hide.length)) && !D.jump) {
        setView({ sort: stored.sort, f: stored.f || [], hide: stored.hide || [] }).then(afterBoot, afterBoot);
        return startBody();
      }
    }
    if (!/[?&]t=/.test(location.search) || (D.view.dropped && D.view.dropped.length)) { history.replaceState(null, '', pageUrl()); }
    persistView();
    startBody();
    afterBoot();
  }
  function startBody() {
    count = D.matched;
    setRows(0, D.rows, D.errors);
    blocks[0] = 'loaded';
    headerHtml();
    if (D.rows.length && visible.length) { sel = { r: 0, c: 0, r2: 0, c2: 0, rows: false }; }
    renderBody(true);
    renderCount();
    paintSelection();
    updateToolbar();
    loadFooter();
  }
  function afterBoot() {
    if (sel) { updateNamebox(); updateFx(); }
    if (D.jump) { jumpToRow(D.jump.row_id, D.jump.column_id); }
    if (REVIEW) { openDrawer('row'); return; }
    else if (D.new && titleInput) { titleInput.focus(); titleInput.select(); }
    else if (sessionStorage.getItem('sheet.selectColumn')) {
      var cid = +sessionStorage.getItem('sheet.selectColumn');
      sessionStorage.removeItem('sheet.selectColumn');
      var ci = colIndex(cid);
      if (ci >= 0 && count) { select(0, ci); }
    } else if (sel) { focusActive(); }
  }

  /** ⌘K row hit (§15): select the matching cell; clear a filter that hides it (Undo restores it, the row stays). */
  function jumpToRow(rowId, colId) {
    var vq = viewQuery({ sort: view.sort, f: view.f, hide: [] });
    api('GET', '/api/grid-rows.php?table_id=' + TABLE.id + (vq ? '&' + vq : '') + '&locate=' + rowId + '&limit=1').then(function (res) {
      if (!res.ok) { return; }
      var pos = res.json.meta.position;
      var ci = colId ? colIndex(colId) : 0;
      if (colId && ci < 0) {
        // The matching column is hidden in this view: show it.
        var c = colById[colId];
        if (c) { view.hide = view.hide.filter(function (s) { return s !== c.slug; }); computeVisible(); persistView(); headerHtml(); renderBody(true); ci = colIndex(colId); }
      }
      if (pos === null) {
        var oldView = { sort: view.sort, f: view.f.slice(), hide: view.hide.slice() };
        setView({ sort: view.sort, f: [], hide: view.hide }).then(function () {
          var row0 = null;
          api('GET', '/api/grid-rows.php?table_id=' + TABLE.id + (view.sort ? '&sort=' + encodeURIComponent(view.sort) : '') + '&locate=' + rowId + '&limit=1').then(function (r2) {
            var p2 = r2.ok ? r2.json.meta.position : 0;
            ensureLoaded(p2, 1).then(function () {
              row0 = rows[p2];
              select(p2, Math.max(0, ci));
              toast('Filter cleared to show “' + rowName(row0) + '”', function () {
                var keep = rowById[rowId];
                setView(oldView, keep ? [keep] : []).then(function () { var k = rowById[rowId]; if (k) { select(k.idx, Math.max(0, colIndex(colId || visible[0].id))); } });
              });
            });
          });
        });
        return;
      }
      ensureLoaded(pos, 1).then(function () { select(pos, Math.max(0, ci)); });
    });
  }

  // Public surface for grid-panels.js and shell.js (search jumps without a reload).
  window.SheetsGrid = {
    data: D, api: api, toast: toast, toastAfterReload: toastAfterReload, esc: esc, plural: plural, isMobile: isMobile, confirm: confirmModal,
    columns: function () { return COLS; }, visible: function () { return visible; }, view: function () { return view; },
    setView: setView, reloadPage: reloadPage, pageUrl: pageUrl, setWidth: setWidth, widths: function () { return widths; },
    select: select, selection: function () { return sel; }, activeRow: activeRow, colIndex: colIndex, count: function () { return count; },
    openDrawer: openDrawer, renderCard: renderCard, undo: undo, redo: redo, focusActive: focusActive, jumpToRow: jumpToRow,
    workbook: function () { return WB; }, setWorkbookVersion: setWorkbookVersion, structureConflict: structureConflict, errMsg: errMsg, errCode: errCode,
    typeLabel: TYPE_LABEL, letter: letter, editTitle: editTitle, filterActive: filterActive, tableTotal: function () { return tableTotal; }
  };
  boot();
})();
