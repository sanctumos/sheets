/* Sanctum Sheets - workbook page panels (VISUAL-SPEC §5.3, §5.7–§5.9, §5.11, §6.6, §6.7, §8.3, §10, §13.1).
 *
 * One floating popover host (#sheet-popover; a bottom sheet below 768px) serves the header ▾ menu, Filter, Sort,
 * hidden columns, Add column, Rename, Change type, Options, Edit formula and the tab ▾ menus. Structural writes use
 * the workbook `version`, reload the page keeping the personal view, and carry their toast (with an Undo that
 * restores the "Before …" revision when the server cut one) across the reload. Also: column resize (personal),
 * the Share modal, the drawer's tabs and History list/diff fragments, the ⋯ menu and the mobile ☰ Menu items.
 * Depends on window.SheetsGrid (grid.js). Nothing animates. */
(function () {
  'use strict';
  var G = window.SheetsGrid;
  if (!G) { return; }
  var D = G.data, esc = G.esc, api = G.api;
  var WB = G.workbook();
  var trashed = !!WB.trashed;
  var pop = document.getElementById('sheet-popover');
  function $(id) { return document.getElementById(id); }
  function bs() { return window.bootstrap; }
  var TYPES = [['text', 'Aa', 'Text'], ['number', '#', 'Number'], ['date', '📅', 'Date'], ['checkbox', '☑', 'Checkbox'], ['single_select', '◉', 'Select']];
  var AGGS = { number: ['sum', 'count', 'average', 'min', 'max'], date: ['count', 'min', 'max'], text: ['count'], single_select: ['count'], checkbox: ['count'] };
  var AGG_LABEL = { sum: 'Sum', count: 'Count', average: 'Average', min: 'Min', max: 'Max' };
  var HINT = 'Math: = [Price] * [Qty]   ·   Join: = [First] & " " & [Last]   ·   Check: = IF([Spent] > [Budget], "Over", "OK")';

  // ------------------------------------------------------------------ popover host
  var popAnchor = null;
  function openPop(anchor, html, label, onReady) {
    if (!pop) { return; }
    closePop(true);
    popAnchor = anchor;
    pop.innerHTML = html;
    pop.setAttribute('aria-label', label);
    pop.hidden = false;
    var sheet = G.isMobile();
    pop.classList.toggle('is-sheet', sheet);
    if (!sheet && anchor) {
      var r = anchor.getBoundingClientRect();
      var w = pop.offsetWidth;
      var left = Math.max(8, Math.min(window.innerWidth - w - 8, r.left));
      var top = r.bottom + 4;
      if (top + pop.offsetHeight > window.innerHeight - 8) { top = Math.max(8, r.top - pop.offsetHeight - 4); }
      pop.style.left = left + 'px';
      pop.style.top = top + 'px';
    } else {
      pop.style.left = '';
      pop.style.top = '';
    }
    if (anchor) { anchor.setAttribute('aria-expanded', 'true'); }
    var first = pop.querySelector('[autofocus], input:not([type=hidden]):not([disabled]), select, textarea, [role=menuitem]:not([aria-disabled=true]), button:not([disabled])');
    if (first) { first.focus(); if (first.select && first.type === 'text') { first.select(); } }
    if (onReady) { onReady(pop); }
  }
  function closePop(silent) {
    if (!pop || pop.hidden) { return; }
    pop.hidden = true;
    pop.innerHTML = '';
    if (popAnchor) {
      popAnchor.setAttribute('aria-expanded', 'false');
      if (!silent && document.contains(popAnchor)) { popAnchor.focus(); }
    }
    popAnchor = null;
  }
  document.addEventListener('mousedown', function (e) {
    if (pop && !pop.hidden && !pop.contains(e.target) && (!popAnchor || !popAnchor.contains(e.target))) { closePop(true); }
  });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && pop && !pop.hidden) { e.preventDefault(); e.stopPropagation(); closePop(false); }
  }, true);
  if (pop) {
    // Menus: arrow keys move between items.
    pop.addEventListener('keydown', function (e) {
      if (e.key !== 'ArrowDown' && e.key !== 'ArrowUp') { return; }
      var items = Array.prototype.slice.call(pop.querySelectorAll('[role=menuitem]:not([aria-disabled=true])'));
      if (!items.length) { return; }
      e.preventDefault();
      var i = items.indexOf(document.activeElement);
      items[(i + (e.key === 'ArrowDown' ? 1 : items.length - 1)) % items.length].focus();
    });
  }
  function menuHtml(items) {
    return '<div class="sheet-menu" role="menu">' + items.map(function (it) {
      if (it === '-') { return '<hr class="sheet-menu__sep" role="separator">'; }
      return '<button type="button" class="sheet-menu__item' + (it.danger ? ' sheet-danger-link' : '') + '" role="menuitem" data-item="' + esc(it.id) + '"'
        + (it.disabled ? ' aria-disabled="true" disabled' : '') + (it.title ? ' title="' + esc(it.title) + '"' : '') + (it.checked !== undefined ? ' aria-checked="' + (it.checked ? 'true' : 'false') + '"' : '') + '>' + esc(it.label) + '</button>';
    }).join('') + '</div>';
  }
  function formError(text) { return '<p class="sheet-pop-error" role="alert"' + (text ? '' : ' hidden') + '>' + esc(text || '') + '</p>'; }
  function showError(msg) {
    var p = pop.querySelector('.sheet-pop-error');
    if (p) { p.textContent = msg; p.hidden = !msg; }
  }

  // ------------------------------------------------------------------ structural writes
  function col(id) { return G.columns().filter(function (c) { return c.id === +id; })[0]; }
  /** POST a structural write with the workbook version; reload with a toast (Undo restores revision_before). */
  function structural(url, body, done, opts) {
    opts = opts || {};
    body.expected_version = G.workbook().version;
    return api('POST', url, body).then(function (res) {
      if (res.ok) {
        var d = res.json.data;
        if (d.workbook) { G.setWorkbookVersion(d.workbook.version); }
        var msg = typeof done === 'function' ? done(d) : done;
        var before = d.revision_before;
        var undo = before ? { action: '/admin/history.php', fields: { action: 'restore', wb: WB.id, version: before.version, return: 'workbook' } } : null;
        if (msg) { G.toastAfterReload(msg + (before ? ' · Version saved first' : ''), undo); }
        if (opts.selectColumn) { try { sessionStorage.setItem('sheet.selectColumn', String(opts.selectColumn(d))); } catch (e) { /* ignore */ } }
        if (opts.go) { window.location.href = opts.go(d); } else { G.reloadPage(); }
        return res;
      }
      if (res.status === 409 && G.errCode(res) === 'workbook.version_conflict') { closePop(true); G.structureConflict(res); return res; }
      if (opts.onError && opts.onError(res)) { return res; }
      if (pop && !pop.hidden && pop.querySelector('.sheet-pop-error')) { showError(G.errMsg(res)); } else { G.toast(G.errMsg(res)); }
      return res;
    }, function () { G.toast('Not saved — you appear to be offline.'); });
  }

  // ------------------------------------------------------------------ header ▾ menu (§5.3)
  function sortWords(c) {
    var t = c.col_type;
    if (t === 'date') { return ['Sort oldest→newest', 'Sort newest→oldest']; }
    if (t === 'number' || t === 'checkbox') { return ['Sort 1→9', 'Sort 9→1']; }
    return ['Sort A→Z', 'Sort Z→A'];
  }
  function headerMenu(th) {
    var c = col(th.getAttribute('data-column-id'));
    if (!c) { return; }
    var vis = G.visible(), i = G.colIndex(c.id), all = G.columns(), ai = all.indexOf(c);
    var sw = sortWords(c), items = [
      { id: 'sort-asc', label: sw[0] }, { id: 'sort-desc', label: sw[1] }, { id: 'filter', label: 'Filter…' }
    ];
    if (!trashed) {
      items.push('-', { id: 'rename', label: 'Rename…' }, { id: 'type', label: 'Change type…' });
      if (c.col_type === 'single_select') { items.push({ id: 'options', label: 'Options…' }); }
      if (c.formula !== null) { items.push({ id: 'formula', label: 'Edit formula…' }); }
      items.push({ id: 'footer', label: 'Footer ▸' + (c.footer ? ' ' + AGG_LABEL[c.footer] : '') });
    }
    items.push({ id: 'hide', label: 'Hide', disabled: i === 0, title: i === 0 ? 'The first column can’t be hidden' : '' });
    if (!trashed) {
      items.push({ id: 'left', label: 'Move left', disabled: ai <= 0 }, { id: 'right', label: 'Move right', disabled: ai >= all.length - 1 },
        '-', { id: 'delete', label: 'Delete column', danger: true, disabled: all.length <= 1, title: all.length <= 1 ? 'A table needs at least one column' : '' });
    }
    var btn = th.querySelector('.sheet-col__menu') || th;
    openPop(btn, menuHtml(items), c.name + ' column menu', function () {
      pop.onclick = function (e) {
        var it = e.target.closest('[data-item]');
        if (!it || it.disabled) { return; }
        var v = G.view(), what = it.getAttribute('data-item');
        if (what === 'sort-asc' || what === 'sort-desc') { closePop(false); G.setView({ sort: (what === 'sort-desc' ? '-' : '') + c.slug, f: v.f, hide: v.hide }); }
        else if (what === 'filter') { filterPop(btn, c.id); }
        else if (what === 'rename') { renamePop(btn, c); }
        else if (what === 'type') { typePop(btn, c); }
        else if (what === 'options') { optionsPop(btn, c); }
        else if (what === 'formula') { formulaPop(btn, c); }
        else if (what === 'footer') { footerPop(btn, c); }
        else if (what === 'hide') { closePop(false); G.setView({ sort: v.sort, f: v.f, hide: v.hide.concat([c.slug]) }); }
        else if (what === 'left' || what === 'right') { closePop(true); moveColumn(c, what === 'left' ? -1 : 1); }
        else if (what === 'delete') { closePop(true); deleteColumn(c); }
      };
    });
    void vis;
  }
  var grid = $('sheet-grid');
  if (grid && grid.tHead) {
    grid.tHead.addEventListener('click', function (e) {
      if (e.target.closest('#sheet-col-add-btn')) { addColumnPop(e.target.closest('#sheet-col-add-btn')); return; }
      var th = e.target.closest('th.sheet-col');
      if (!th) { return; }
      if (e.target.closest('.sheet-col__menu')) { headerMenu(th); return; }
      if (!e.target.closest('.sheet-col__resize')) { th.focus(); }
    });
    grid.tHead.addEventListener('keydown', function (e) {
      var th = e.target.closest('th.sheet-col');
      if (!th) { return; }
      if (e.key === 'Enter' || e.key === ' ' || (e.key === 'ArrowDown' && e.altKey)) { e.preventDefault(); headerMenu(th); return; }
      if (e.key === 'ArrowLeft' || e.key === 'ArrowRight') {
        e.preventDefault();
        var sib = e.key === 'ArrowLeft' ? th.previousElementSibling : th.nextElementSibling;
        if (sib && sib.classList.contains('sheet-col')) { sib.focus(); }
      }
      if (e.key === 'ArrowDown' && !e.altKey) { e.preventDefault(); var ci = G.colIndex(+th.getAttribute('data-column-id')); var s = G.selection(); G.select(s ? s.r : 0, ci); }
    });
    // Column resize: personal widths in localStorage (§3), pointer drag on the header edge.
    grid.tHead.addEventListener('pointerdown', function (e) {
      var h = e.target.closest('.sheet-col__resize');
      if (!h) { return; }
      e.preventDefault();
      var th = h.closest('th.sheet-col'), id = +th.getAttribute('data-column-id'), x0 = e.clientX, w0 = th.offsetWidth;
      h.setPointerCapture(e.pointerId);
      function move(ev) { th.style.width = Math.max(64, Math.min(480, w0 + ev.clientX - x0)) + 'px'; }
      function up(ev) { h.removeEventListener('pointermove', move); h.removeEventListener('pointerup', up); G.setWidth(id, w0 + ev.clientX - x0); th.style.width = ''; }
      h.addEventListener('pointermove', move);
      h.addEventListener('pointerup', up);
    });
    grid.tHead.addEventListener('dblclick', function (e) {
      var h = e.target.closest('.sheet-col__resize');
      if (!h) { return; }
      var id = +h.closest('th.sheet-col').getAttribute('data-column-id'), w = G.widths();
      delete w[id];
      G.setWidth(id, 160);
    });
  }

  // ------------------------------------------------------------------ Filter / Sort / hidden (§5.9)
  function parseF(f) { var p = f.split(':'); return { slug: p[0], op: p[1], val: p.slice(2).join(':') }; }
  function filterRow(c, cur) {
    var t = c.col_type, op = cur ? cur.op : '', val = cur ? cur.val : '';
    var name = 'flt-' + c.id;
    var ops;
    if (t === 'text') { ops = [['', 'Any'], ['contains', 'contains'], ['empty', 'is empty']]; }
    else if (t === 'number') { ops = [['', 'Any'], ['eq', '='], ['ne', '≠'], ['lt', '<'], ['gt', '>'], ['empty', 'is empty']]; }
    else if (t === 'date') { ops = [['', 'Any'], ['before', 'before'], ['after', 'after'], ['between', 'between'], ['empty', 'is empty']]; }
    else if (t === 'checkbox') { ops = [['', 'Any'], ['checked', 'checked'], ['unchecked', 'unchecked']]; }
    var h = '<fieldset class="sheet-filter-row" data-column-id="' + c.id + '" data-slug="' + esc(c.slug) + '"><legend class="sheet-filter-row__name">' + esc(c.name) + '</legend>';
    if (t === 'single_select') {
      var chosen = op === 'any' ? val.replace(/\\,/g, '\u0000').split(',').map(function (s) { return s.replace(/\u0000/g, ','); }) : [];
      h += '<div class="sheet-filter-any" data-op="any">' + (c.options || []).map(function (o) {
        return '<label class="sheet-chip-radio"><input type="checkbox" value="' + esc(o.label) + '"' + (chosen.indexOf(o.label) >= 0 ? ' checked' : '') + '> <span class="sheet-opt" data-slot="' + o.slot + '">' + esc(o.label) + '</span></label>';
      }).join('') + '</div>';
    } else {
      var b = val.split(',');
      h += '<select class="form-select form-select-sm sheet-filter-op" aria-label="' + esc(c.name) + ' condition">' + ops.map(function (o) { return '<option value="' + o[0] + '"' + (o[0] === op ? ' selected' : '') + '>' + esc(o[1]) + '</option>'; }).join('') + '</select>';
      if (t === 'text' || t === 'number') { h += '<input class="form-control form-control-sm sheet-filter-val" aria-label="' + esc(c.name) + ' value" value="' + esc(op === 'empty' ? '' : val) + '"' + (t === 'number' ? ' inputmode="decimal"' : '') + '>'; }
      if (t === 'date') {
        h += '<input type="date" class="form-control form-control-sm sheet-filter-val" aria-label="' + esc(c.name) + ' date" value="' + esc(op === 'between' ? b[0] : (op === 'empty' ? '' : val)) + '">'
          + '<input type="date" class="form-control form-control-sm sheet-filter-val2" aria-label="' + esc(c.name) + ' end date" value="' + esc(op === 'between' ? (b[1] || '') : '') + '"' + (op === 'between' ? '' : ' hidden') + '>';
      }
    }
    void name;
    return h + '</fieldset>';
  }
  function filterPop(anchor, focusColId) {
    var v = G.view(), cur = {};
    v.f.forEach(function (f) { var p = parseF(f); cur[p.slug] = p; });
    var h = '<form class="sheet-pop sheet-filter-pop" novalidate><h2 class="sheet-pop__title">Filter</h2><div class="sheet-filter-list">'
      + G.columns().map(function (c) { return filterRow(c, cur[c.slug]); }).join('') + '</div>' + formError('')
      + '<div class="sheet-pop__foot"><button type="button" class="btn btn-link btn-sm" data-f="clear">Clear all</button><button type="submit" class="btn btn-primary btn-sm">Apply</button></div></form>';
    openPop(anchor, h, 'Filter', function () {
      var form = pop.querySelector('form');
      if (focusColId) { var fs = form.querySelector('[data-column-id="' + focusColId + '"] select, [data-column-id="' + focusColId + '"] input'); if (fs) { fs.focus(); } }
      form.addEventListener('change', function (e) {
        if (e.target.classList.contains('sheet-filter-op')) {
          var row = e.target.closest('.sheet-filter-row'), v2 = row.querySelector('.sheet-filter-val2');
          if (v2) { v2.hidden = e.target.value !== 'between'; }
        }
      });
      form.querySelector('[data-f="clear"]').addEventListener('click', function () { closePop(false); G.setView({ sort: v.sort, f: [], hide: v.hide }); });
      form.addEventListener('submit', function (e) {
        e.preventDefault();
        var out = [], bad = '';
        form.querySelectorAll('.sheet-filter-row').forEach(function (row) {
          var slug = row.getAttribute('data-slug'), c = col(row.getAttribute('data-column-id'));
          var any = row.querySelector('[data-op="any"]');
          if (any) {
            var picked = Array.prototype.map.call(any.querySelectorAll('input:checked'), function (i) { return i.value.replace(/,/g, '\\,'); });
            if (picked.length) { out.push(slug + ':any:' + picked.join(',')); }
            return;
          }
          var op = row.querySelector('.sheet-filter-op').value;
          if (!op) { return; }
          var val = row.querySelector('.sheet-filter-val'), val2 = row.querySelector('.sheet-filter-val2');
          var x = val ? val.value.trim() : '';
          if (op === 'empty' || op === 'checked' || op === 'unchecked') { out.push(slug + ':' + op); return; }
          if (c.col_type === 'number') { x = x.replace(/,/g, ''); if (!/^[+-]?(\d+(\.\d*)?|\.\d+)$/.test(x)) { bad = bad || c.name + ': expected a number'; return; } }
          if (x === '') { bad = bad || c.name + ': enter a value'; return; }
          if (op === 'between') { var y = val2 ? val2.value : ''; if (!y) { bad = bad || c.name + ': pick both dates'; return; } x = x + ',' + y; }
          out.push(slug + ':' + op + ':' + x);
        });
        if (bad) { showError(bad); return; }
        closePop(false);
        G.setView({ sort: v.sort, f: out, hide: v.hide });
      });
    });
  }
  function sortPop(anchor) {
    var v = G.view(), cur = v.sort ? v.sort.replace(/^-/, '') : '', desc = v.sort && v.sort.charAt(0) === '-';
    var h = '<form class="sheet-pop sheet-sort-pop"><h2 class="sheet-pop__title">Sort</h2><label class="form-label" for="sheet-sort-col">Column</label>'
      + '<select id="sheet-sort-col" class="form-select form-select-sm"><option value="">Stored order</option>' + G.columns().map(function (c) { return '<option value="' + esc(c.slug) + '"' + (c.slug === cur ? ' selected' : '') + '>' + esc(c.name) + '</option>'; }).join('') + '</select>'
      + '<div class="btn-group mt-2" role="group" aria-label="Direction"><input type="radio" class="btn-check" name="sort_dir" id="sort-asc" value=""' + (desc ? '' : ' checked') + '><label class="btn btn-sm btn-outline-secondary" for="sort-asc">Ascending</label>'
      + '<input type="radio" class="btn-check" name="sort_dir" id="sort-desc" value="-"' + (desc ? ' checked' : '') + '><label class="btn btn-sm btn-outline-secondary" for="sort-desc">Descending</label></div>'
      + '<div class="sheet-pop__foot"><button type="submit" class="btn btn-primary btn-sm">Apply</button></div></form>';
    openPop(anchor, h, 'Sort', function () {
      pop.querySelector('form').addEventListener('submit', function (e) {
        e.preventDefault();
        var s = $('sheet-sort-col').value, d = pop.querySelector('input[name=sort_dir]:checked').value;
        closePop(false);
        G.setView({ sort: s ? d + s : null, f: v.f, hide: v.hide });
      });
    });
  }
  function hiddenPop(anchor) {
    var v = G.view();
    var h = '<form class="sheet-pop sheet-hidden-pop"><h2 class="sheet-pop__title">Columns</h2><p class="sheet-muted small">Hiding a column only hides it for you.</p>'
      + G.columns().map(function (c, i) {
        return '<div class="form-check"><input class="form-check-input" type="checkbox" id="hid-' + c.id + '" value="' + esc(c.slug) + '"' + (v.hide.indexOf(c.slug) < 0 ? ' checked' : '') + (i === 0 ? ' disabled title="The first column can’t be hidden"' : '') + '><label class="form-check-label" for="hid-' + c.id + '">' + esc(c.name) + '</label></div>';
      }).join('') + '<div class="sheet-pop__foot"><button type="button" class="btn btn-link btn-sm" data-h="all">Show all</button><button type="submit" class="btn btn-primary btn-sm">Apply</button></div></form>';
    openPop(anchor, h, 'Hidden columns', function () {
      var form = pop.querySelector('form');
      form.querySelector('[data-h="all"]').addEventListener('click', function () { closePop(false); G.setView({ sort: v.sort, f: v.f, hide: [] }); });
      form.addEventListener('submit', function (e) {
        e.preventDefault();
        var hide = Array.prototype.map.call(form.querySelectorAll('input[type=checkbox]:not(:checked):not(:disabled)'), function (i) { return i.value; });
        closePop(false);
        G.setView({ sort: v.sort, f: v.f, hide: hide });
      });
    });
  }
  function on(id, fn) { var el = $(id); if (el) { el.addEventListener('click', function () { fn(el); }); } }
  on('sheet-filter-btn', function (el) { filterPop(el); });
  on('sheet-sort-btn', function (el) { sortPop(el); });
  on('sheet-hidden-btn', function (el) { hiddenPop(el); });

  // ------------------------------------------------------------------ Add column (§5.7) + formula editor (§6.6)
  function typeSeg(name, current, formula) {
    return '<div class="sheet-seg" role="radiogroup" aria-label="' + (formula ? 'Result' : 'Type') + '">' + TYPES.map(function (t) {
      var dis = formula && t[0] === 'single_select';
      return '<input type="radio" class="btn-check" name="' + name + '" id="' + name + '-' + t[0] + '" value="' + t[0] + '"' + (t[0] === current ? ' checked' : '') + (dis ? ' disabled' : '') + '>'
        + '<label class="btn btn-sm btn-outline-secondary" for="' + name + '-' + t[0] + '"><span aria-hidden="true">' + t[1] + '</span> ' + t[2] + '</label>';
    }).join('') + '</div>';
  }
  function optionsArea(id, opts) {
    return '<div class="sheet-options-edit"><label class="form-label" for="' + id + '">Options, one per line</label><div class="sheet-options-edit__row">'
      + '<textarea id="' + id + '" class="form-control form-control-sm" rows="5">' + esc((opts || []).map(function (o) { return o.label; }).join('\n')) + '</textarea>'
      + '<div class="sheet-options-edit__swatches" aria-hidden="true"></div></div></div>';
  }
  /** Lines → [{label, slot}] keeping existing slots by label, new ones taking the next slot in order. */
  function optionList(text, existing, slotOverrides) {
    var have = {};
    (existing || []).forEach(function (o) { have[o.label.toLowerCase()] = o.slot; });
    var seen = {}, out = [], err = '', n = 0;
    text.split(/\r?\n/).forEach(function (l) {
      var label = l.trim();
      if (!label) { return; }
      if (label.length > 100) { err = err || 'Options are limited to 100 characters.'; return; }
      if (seen[label.toLowerCase()]) { err = err || 'Option “' + label + '” is listed twice.'; return; }
      seen[label.toLowerCase()] = true;
      var slot = slotOverrides && slotOverrides[label.toLowerCase()] || have[label.toLowerCase()] || (n % 6) + 1;
      n++;
      out.push({ label: label, slot: slot });
    });
    if (out.length > 100) { err = 'Up to 100 options.'; }
    if (!out.length && !err) { err = 'Add at least one option.'; }
    return { options: out, error: err };
  }
  function swatchSync(area, existing, overrides, cyclable) {
    var box = area.parentNode.querySelector('.sheet-options-edit__swatches');
    var list = optionList(area.value, existing, overrides).options;
    box.innerHTML = list.map(function (o) {
      return cyclable ? '<button type="button" class="sheet-swatch" data-label="' + esc(o.label) + '" data-slot="' + o.slot + '" title="Change colour of ' + esc(o.label) + '" aria-label="Change colour of ' + esc(o.label) + '"></button>'
        : '<span class="sheet-swatch" data-slot="' + o.slot + '"></span>';
    }).join('');
    if (cyclable) { box.removeAttribute('aria-hidden'); }
  }
  /** Formula input: `[` offers a column-name list; validation debounced 300ms server-side. */
  function wireFormula(input, list, msg, getType, selfId, onState) {
    var timer = null, seq = 0, picks = [], active = 0;
    function validate() {
      clearTimeout(timer);
      onState(false);
      timer = setTimeout(function () {
        var my = ++seq;
        var body = { table_id: D.table.id, formula: input.value, col_type: getType() };
        if (selfId) { body.column_id = selfId; }
        api('POST', '/api/validate-formula.php', body).then(function (res) {
          if (my !== seq) { return; }
          var d = res.ok ? res.json.data : null;
          if (d && d.valid) { msg.hidden = true; msg.textContent = ''; onState(true); }
          else { msg.hidden = false; msg.textContent = d ? d.error.message : G.errMsg(res); onState(false); }
        });
      }, 300);
    }
    function refList() {
      var pos = input.selectionStart, before = input.value.slice(0, pos), open = before.lastIndexOf('['), close = before.lastIndexOf(']');
      if (open < 0 || close > open) { list.hidden = true; picks = []; return; }
      var q = before.slice(open + 1).toLowerCase();
      picks = G.columns().filter(function (c) { return c.id !== selfId && c.name.toLowerCase().indexOf(q) >= 0; }).slice(0, 8);
      active = Math.min(active, Math.max(0, picks.length - 1));
      list.hidden = !picks.length;
      list.innerHTML = picks.map(function (c, i) { return '<li role="option" id="fx-ref-' + i + '" aria-selected="' + (i === active ? 'true' : 'false') + '" data-i="' + i + '">' + esc(c.name) + '</li>'; }).join('');
    }
    function insert(i) {
      var c = picks[i];
      if (!c) { return; }
      var pos = input.selectionStart, before = input.value.slice(0, pos), open = before.lastIndexOf('[');
      var ins = '[' + c.name.replace(/\]/g, ']]') + ']';
      input.value = input.value.slice(0, open) + ins + input.value.slice(pos);
      input.setSelectionRange(open + ins.length, open + ins.length);
      list.hidden = true;
      validate();
    }
    input.addEventListener('input', function () { active = 0; refList(); validate(); });
    input.addEventListener('keydown', function (e) {
      if (list.hidden) { return; }
      if (e.key === 'ArrowDown' || e.key === 'ArrowUp') { e.preventDefault(); active = (active + (e.key === 'ArrowDown' ? 1 : picks.length - 1)) % picks.length; refList(); }
      if (e.key === 'Enter') { e.preventDefault(); insert(active); }
      if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); list.hidden = true; }
    });
    list.addEventListener('mousedown', function (e) { var li = e.target.closest('li[data-i]'); if (li) { e.preventDefault(); insert(+li.getAttribute('data-i')); } });
    return validate;
  }
  function formulaBlock(value) {
    return '<label class="form-label visually-hidden" for="sheet-formula-input">Formula</label><div class="sheet-formula-wrap">'
      + '<input id="sheet-formula-input" class="form-control form-control-sm sheet-formula-input" autocomplete="off" spellcheck="false" value="' + esc(value) + '" role="combobox" aria-controls="sheet-formula-refs" aria-expanded="false" aria-describedby="sheet-formula-hint">'
      + '<ul id="sheet-formula-refs" class="sheet-editor__list" role="listbox" hidden></ul></div>'
      + '<p id="sheet-formula-hint" class="sheet-formula-hint">' + esc(HINT) + '</p><p class="sheet-formula-msg" role="alert" hidden></p>';
  }
  function addColumnPop(anchor) {
    var names = G.columns().map(function (c) { return c.name.toLowerCase(); });
    var n = G.columns().length + 1;
    while (names.indexOf(('Column ' + n).toLowerCase()) >= 0) { n++; }
    var h = '<form class="sheet-pop sheet-addcol-pop" novalidate><h2 class="sheet-pop__title">Add column</h2>'
      + '<label class="form-label" for="sheet-newcol-name">Name</label><input id="sheet-newcol-name" class="form-control form-control-sm" value="Column ' + n + '" maxlength="200" autofocus>'
      + '<p class="form-label mt-2 mb-1" data-type-label>Type</p>' + typeSeg('newcol_type', 'text', false)
      + '<div data-options hidden>' + optionsArea('sheet-newcol-options', []) + '</div>'
      + '<details id="sheet-col-formula" class="sheet-col-formula"><summary>= Compute with a formula</summary>' + formulaBlock('= ') + '</details>'
      + formError('') + '<div class="sheet-pop__foot"><button type="submit" class="btn btn-primary btn-sm" id="sheet-addcol-go">Add column</button></div></form>';
    openPop(anchor, h, 'Add column', function () {
      var form = pop.querySelector('form'), det = $('sheet-col-formula'), go = $('sheet-addcol-go'), nameIn = $('sheet-newcol-name');
      var area = $('sheet-newcol-options'), optWrap = form.querySelector('[data-options]');
      var fOk = false;
      function type() { var r = form.querySelector('input[name=newcol_type]:checked'); return r ? r.value : 'text'; }
      function sync() {
        optWrap.hidden = det.open || type() !== 'single_select';
        go.disabled = det.open && !fOk;
        form.querySelector('[data-type-label]').textContent = det.open ? 'Result' : 'Type';
        form.querySelector('.sheet-seg').setAttribute('aria-label', det.open ? 'Result' : 'Type');
        form.querySelector('#newcol_type-single_select').disabled = det.open;
      }
      var validate = wireFormula($('sheet-formula-input'), $('sheet-formula-refs'), form.querySelector('.sheet-formula-msg'), type, null, function (ok) { fOk = ok; sync(); });
      det.addEventListener('toggle', function () {
        if (det.open) {
          if (type() === 'single_select' || type() === 'text') { $('newcol_type-number').checked = true; }
          var fi = $('sheet-formula-input'); fi.focus(); fi.setSelectionRange(fi.value.length, fi.value.length); validate();
        }
        sync();
      });
      form.addEventListener('change', function (e) { if (e.target.name === 'newcol_type') { sync(); if (det.open) { validate(); } } });
      area.addEventListener('input', function () { swatchSync(area, [], null, false); });
      nameIn.addEventListener('input', function () { showError(''); });
      sync();
      form.addEventListener('submit', function (e) {
        e.preventDefault();
        var name = nameIn.value.trim();
        if (!name) { showError('Name the column.'); nameIn.focus(); return; }
        var clash = G.columns().filter(function (c) { return c.name.toLowerCase() === name.toLowerCase(); })[0];
        if (clash) { showError('There’s already a column called ' + clash.name + '.'); nameIn.focus(); return; }
        var body = { table_id: D.table.id, name: name, col_type: type() };
        if (det.open) { body.formula = $('sheet-formula-input').value; }
        else if (type() === 'single_select') {
          var o = optionList(area.value, [], null);
          if (o.error) { showError(o.error); area.focus(); return; }
          body.options = o.options;
        }
        go.disabled = true;
        structural('/api/create-column.php', body, function (d) { return 'Added column ' + d.column.name + '.'; }, { selectColumn: function (d) { return d.column.id; } })
          .then(function (res) { if (res && !res.ok) { go.disabled = false; } });
      });
    });
  }
  function formulaPop(anchor, c) {
    var h = '<form class="sheet-pop sheet-formula-pop" novalidate><h2 class="sheet-pop__title">Formula for ' + esc(c.name) + '</h2>' + formulaBlock(c.formula_display || '= ')
      + '<p class="form-label mt-2 mb-1">Result</p>' + typeSeg('fcol_type', c.col_type, true) + formError('')
      + '<div class="sheet-pop__foot"><button type="button" class="btn btn-link btn-sm" data-remove>Remove formula</button><button type="submit" class="btn btn-primary btn-sm" id="sheet-formula-save">Save formula</button></div></form>';
    openPop(anchor, h, 'Edit formula', function () {
      var form = pop.querySelector('form'), save = $('sheet-formula-save');
      function type() { return form.querySelector('input[name=fcol_type]:checked').value; }
      var validate = wireFormula($('sheet-formula-input'), $('sheet-formula-refs'), form.querySelector('.sheet-formula-msg'), type, c.id, function (ok) { save.disabled = !ok; });
      validate();
      form.addEventListener('change', function (e) { if (e.target.name === 'fcol_type') { validate(); } });
      form.querySelector('[data-remove]').addEventListener('click', function () {
        structural('/api/update-column.php', { id: c.id, formula: null }, c.name + ' is now a plain ' + G.typeLabel[c.col_type] + ' column.');
      });
      form.addEventListener('submit', function (e) {
        e.preventDefault();
        var body = { id: c.id, formula: $('sheet-formula-input').value };
        if (type() !== c.col_type) { body.col_type = type(); }
        save.disabled = true;
        structural('/api/update-column.php', body, 'Saved the formula of ' + c.name + '.').then(function (res) { if (res && !res.ok) { save.disabled = false; } });
      });
    });
  }
  var fxEdit = document.querySelector('.sheet-fx-edit');
  if (fxEdit) { fxEdit.addEventListener('click', function () { var c = col(fxEdit.getAttribute('data-column-id')); if (c) { formulaPop(fxEdit, c); } }); }

  // ------------------------------------------------------------------ Rename / Change type / Options / Footer / Move / Delete (§5.8)
  function renamePop(anchor, c) {
    var h = '<form class="sheet-pop" novalidate><h2 class="sheet-pop__title">Rename column</h2><label class="form-label" for="sheet-rename-col">Name</label>'
      + '<input id="sheet-rename-col" class="form-control form-control-sm" value="' + esc(c.name) + '" maxlength="200" autofocus>' + formError('')
      + '<div class="sheet-pop__foot"><button type="submit" class="btn btn-primary btn-sm">Rename</button></div></form>';
    openPop(anchor, h, 'Rename column', function () {
      pop.querySelector('form').addEventListener('submit', function (e) {
        e.preventDefault();
        var name = $('sheet-rename-col').value.trim();
        if (!name || name === c.name) { closePop(false); return; }
        var clash = G.columns().filter(function (x) { return x.id !== c.id && x.name.toLowerCase() === name.toLowerCase(); })[0];
        if (clash) { showError('There’s already a column called ' + clash.name + '.'); return; }
        structural('/api/update-column.php', { id: c.id, name: name }, 'Renamed ' + c.name + ' to ' + name + '.');
      });
    });
  }
  function columnCount(c) {
    return api('GET', '/api/grid-rows.php?table_id=' + D.table.id + '&limit=1&count_column=' + c.id).then(function (res) { return res.ok ? (res.json.meta.column_values || 0) : 0; }, function () { return 0; });
  }
  function typePop(anchor, c) {
    var isF = c.formula !== null;
    var h = '<form class="sheet-pop" novalidate><h2 class="sheet-pop__title">Change type of ' + esc(c.name) + '</h2>' + typeSeg('chtype', c.col_type, isF)
      + '<div data-options hidden>' + optionsArea('sheet-chtype-options', []) + '</div><p class="sheet-dryrun sheet-muted" data-dryrun hidden></p>' + formError('')
      + '<div class="sheet-pop__foot"><button type="submit" class="btn btn-primary btn-sm" id="sheet-chtype-go">Change type</button></div></form>';
    openPop(anchor, h, 'Change type', function () {
      var form = pop.querySelector('form'), area = $('sheet-chtype-options'), dry = form.querySelector('[data-dryrun]'), confirmClear = false;
      function type() { return form.querySelector('input[name=chtype]:checked').value; }
      form.addEventListener('change', function () { form.querySelector('[data-options]').hidden = type() !== 'single_select'; confirmClear = false; dry.hidden = true; });
      area.addEventListener('input', function () { swatchSync(area, [], null, false); });
      form.addEventListener('submit', function (e) {
        e.preventDefault();
        var t = type();
        if (t === c.col_type) { closePop(false); return; }
        var body = { id: c.id, col_type: t };
        if (t === 'single_select') { var o = optionList(area.value, [], null); if (o.error) { showError(o.error); return; } body.options = o.options; }
        if (confirmClear) { body.clear_invalid = true; }
        structural('/api/update-column.php', body, function (d) { return 'Changed ' + c.name + ' to ' + G.typeLabel[t] + (d.cleared_cells ? ' · ' + G.plural(d.cleared_cells, 'value') + ' cleared' : '') + '.'; }, {
          onError: function (res) {
            if (G.errCode(res) !== 'column.incompatible_values') { return false; }
            var bad = res.json.error_object.details && res.json.error_object.details.invalid_count || res.json.invalid_count || 0;
            columnCount(c).then(function (total) {
              var what = { number: 'numbers', date: 'dates', checkbox: 'checkboxes', single_select: 'options', text: 'text' }[t];
              dry.textContent = Math.max(0, total - bad).toLocaleString() + ' values convert · ' + bad.toLocaleString() + ' can’t become ' + what + ' and will be cleared.';
              dry.hidden = false;
              confirmClear = true;
              $('sheet-chtype-go').textContent = 'Change type';
            });
            return true;
          }
        });
      });
    });
  }
  function optionsPop(anchor, c) {
    var overrides = {};
    var h = '<form class="sheet-pop" novalidate><h2 class="sheet-pop__title">Options for ' + esc(c.name) + '</h2>' + optionsArea('sheet-opts-edit', c.options)
      + '<p class="sheet-dryrun" data-dryrun hidden></p>' + formError('') + '<div class="sheet-pop__foot"><button type="submit" class="btn btn-primary btn-sm">Save options</button></div></form>';
    openPop(anchor, h, 'Options', function () {
      var form = pop.querySelector('form'), area = $('sheet-opts-edit'), dry = form.querySelector('[data-dryrun]'), confirmClear = false;
      swatchSync(area, c.options, overrides, true);
      area.addEventListener('input', function () { confirmClear = false; dry.hidden = true; swatchSync(area, c.options, overrides, true); });
      form.addEventListener('click', function (e) {
        var sw = e.target.closest('button.sheet-swatch');
        if (!sw) { return; }
        overrides[sw.getAttribute('data-label').toLowerCase()] = (+sw.getAttribute('data-slot') % 6) + 1;
        swatchSync(area, c.options, overrides, true);
      });
      form.addEventListener('submit', function (e) {
        e.preventDefault();
        var o = optionList(area.value, c.options, overrides);
        if (o.error) { showError(o.error); return; }
        var body = { id: c.id, options: o.options };
        if (confirmClear) { body.clear_invalid = true; }
        structural('/api/update-column.php', body, 'Saved the options of ' + c.name + '.', {
          onError: function (res) {
            if (G.errCode(res) !== 'column.incompatible_values') { return false; }
            var bad = (res.json.error_object.details && res.json.error_object.details.invalid_count) || res.json.invalid_count || 0;
            var keep = o.options.map(function (x) { return x.label; });
            var gone = (c.options || []).filter(function (x) { return keep.indexOf(x.label) < 0; }).map(function (x) { return '“' + x.label + '”'; });
            dry.textContent = G.plural(bad, 'cell') + ' use' + (bad === 1 ? 's' : '') + ' ' + (gone.length ? gone.join(', ') : 'removed options') + ' and will be cleared.';
            dry.hidden = false;
            confirmClear = true;
            return true;
          }
        });
      });
    });
  }
  function footerPop(anchor, c) {
    var items = [{ id: '', label: 'None', checked: !c.footer }].concat((AGGS[c.col_type] || []).map(function (a) {
      return { id: a, label: c.col_type === 'checkbox' && a === 'count' ? 'Count (checked)' : AGG_LABEL[a], checked: c.footer === a };
    }));
    openPop(anchor, menuHtml(items.map(function (i) { return { id: 'agg:' + i.id, label: (i.checked ? '✓ ' : '') + i.label, checked: i.checked }; })), 'Footer for ' + c.name, function () {
      pop.onclick = function (e) {
        var it = e.target.closest('[data-item]');
        if (!it) { return; }
        var a = it.getAttribute('data-item').slice(4);
        if ((a || null) === (c.footer || null)) { closePop(false); return; }
        structural('/api/update-column.php', { id: c.id, footer: a || null }, a ? c.name + ' footer: ' + AGG_LABEL[a] + '.' : 'Removed the footer of ' + c.name + '.');
      };
    });
  }
  /** Shared column order (§5.3): swap sort_order with the neighbour, two structural writes. */
  function moveColumn(c, dir) {
    var all = G.columns(), i = all.indexOf(c), n = all[i + dir];
    if (!n) { return; }
    var a = c.sort_order, b = n.sort_order;
    if (a === b) { b = a + dir; }
    api('POST', '/api/update-column.php', { id: c.id, sort_order: b, expected_version: G.workbook().version }).then(function (res) {
      if (!res.ok) { if (res.status === 409) { G.structureConflict(res); } else { G.toast(G.errMsg(res)); } return; }
      G.setWorkbookVersion(res.json.data.workbook.version);
      structural('/api/update-column.php', { id: n.id, sort_order: a }, 'Moved ' + c.name + ' ' + (dir < 0 ? 'left' : 'right') + '.', { selectColumn: function () { return c.id; } });
    });
  }
  function deleteColumn(c) {
    columnCount(c).then(function (n) {
      var users = G.columns().filter(function (x) { return x.id !== c.id && x.formula && x.formula.indexOf('[#' + c.id + ']') >= 0; });
      var text = 'Delete ' + c.name + '? ' + G.plural(n, 'value') + ' will be removed. A version is saved first.';
      if (users.length) { text += ' Used by the formula in ' + users.map(function (u) { return u.name; }).join(', ') + '.'; }
      G.confirm(text, 'Delete column', function () { structural('/api/delete-column.php', { id: c.id }, 'Deleted column ' + c.name + '.'); });
    });
  }

  // ------------------------------------------------------------------ table tabs (§5.11)
  function tableById(id) { return D.tables.filter(function (t) { return t.id === +id; })[0]; }
  function tableUrl(t) { return '/admin/workbook.php?id=' + WB.id + '&t=' + encodeURIComponent(t.slug); }
  function newTable() {
    var names = D.tables.map(function (t) { return t.name.toLowerCase(); }), n = D.tables.length + 1;
    while (names.indexOf(('Table ' + n).toLowerCase()) >= 0) { n++; }
    api('POST', '/api/create-table.php', { workbook_id: WB.id, name: 'Table ' + n, expected_version: G.workbook().version }).then(function (res) {
      if (!res.ok) { if (res.status === 409) { G.structureConflict(res); } else { G.toast(G.errMsg(res)); } return; }
      var t = res.json.data.table;
      G.setWorkbookVersion(res.json.data.workbook.version);
      api('POST', '/api/create-column.php', { table_id: t.id, name: 'Name', col_type: 'text', expected_version: G.workbook().version }).then(function () {
        api('POST', '/api/create-row.php', { table_id: t.id }).then(function () { window.location.href = tableUrl(t); }, function () { window.location.href = tableUrl(t); });
      });
    });
  }
  function tabAddMenu(anchor) {
    openPop(anchor, menuHtml([{ id: 'new', label: 'New table' }, { id: 'import', label: 'Import CSV as new table' }]), 'Add a table', function () {
      pop.onclick = function (e) {
        var it = e.target.closest('[data-item]');
        if (!it) { return; }
        closePop(true);
        if (it.getAttribute('data-item') === 'new') { newTable(); } else { window.location.href = '/admin/import.php?mode=table&wb=' + WB.id; }
      };
    });
  }
  function exportUrl(t, shown) {
    var u = '/admin/export.php?wb=' + WB.id + '&t=' + encodeURIComponent(t.slug);
    if (shown) {
      var v = G.view();
      u += '&shown=1' + (v.sort ? '&sort=' + encodeURIComponent(v.sort) : '') + v.f.map(function (f) { return '&f=' + encodeURIComponent(f); }).join('') + (v.hide.length ? '&hide=' + encodeURIComponent(v.hide.join(',')) : '');
    }
    return u;
  }
  function tableItems(t) {
    var i = D.tables.indexOf(t), current = t.id === D.table.id;
    var items = [{ id: 'rename', label: 'Rename…' }, { id: 'left', label: 'Move left', disabled: i <= 0 }, { id: 'right', label: 'Move right', disabled: i >= D.tables.length - 1 },
      { id: 'import', label: 'Import CSV into this table' }, { id: 'export', label: 'Export CSV' }];
    if (current && G.filterActive()) { items.push({ id: 'export-shown', label: 'Export ' + G.count().toLocaleString() + ' shown rows' }); }
    items.push('-', { id: 'delete', label: 'Delete table', danger: true, disabled: D.tables.length <= 1, title: D.tables.length <= 1 ? 'A workbook needs at least one table' : '' });
    return items;
  }
  function tableAction(t, what, anchor) {
    if (what === 'rename') {
      openPop(anchor, '<form class="sheet-pop" novalidate><h2 class="sheet-pop__title">Rename table</h2><label class="form-label" for="sheet-rename-table">Name</label><input id="sheet-rename-table" class="form-control form-control-sm" maxlength="200" value="' + esc(t.name) + '" autofocus>' + formError('') + '<div class="sheet-pop__foot"><button type="submit" class="btn btn-primary btn-sm">Rename</button></div></form>', 'Rename table', function () {
        pop.querySelector('form').addEventListener('submit', function (e) {
          e.preventDefault();
          var name = $('sheet-rename-table').value.trim();
          if (!name || name === t.name) { closePop(false); return; }
          structural('/api/update-table.php', { id: t.id, name: name }, 'Renamed table ' + t.name + ' to ' + name + '.', { go: function (d) { return t.id === D.table.id ? tableUrl(d.table) + '&' + G.pageUrl().split('?')[1].replace(/^id=\d+&t=[^&]*&?/, '') : window.location.href; } });
        });
      });
      return;
    }
    closePop(true);
    if (what === 'left' || what === 'right') {
      var dir = what === 'left' ? -1 : 1, i = D.tables.indexOf(t), n = D.tables[i + dir];
      if (!n) { return; }
      // Tables carry no sort_order in the data island: assign the swapped positions (1-based) to both.
      api('POST', '/api/update-table.php', { id: t.id, sort_order: i + dir + 1, expected_version: G.workbook().version }).then(function (res) {
        if (!res.ok) { if (res.status === 409) { G.structureConflict(res); } else { G.toast(G.errMsg(res)); } return; }
        G.setWorkbookVersion(res.json.data.workbook.version);
        var rest = D.tables.slice();
        rest.splice(i, 1);
        rest.splice(i + dir, 0, t);
        var chain = Promise.resolve();
        rest.forEach(function (x, k) {
          if (x.id === t.id) { return; }
          chain = chain.then(function () {
            return api('POST', '/api/update-table.php', { id: x.id, sort_order: k + 1, expected_version: G.workbook().version }).then(function (r) { if (r.ok) { G.setWorkbookVersion(r.json.data.workbook.version); } });
          });
        });
        chain.then(function () { G.toastAfterReload('Moved ' + t.name + ' ' + (dir < 0 ? 'left' : 'right') + '.'); G.reloadPage(); });
      });
      return;
    }
    if (what === 'import') { window.location.href = '/admin/import.php?mode=append&wb=' + WB.id + '&t=' + encodeURIComponent(t.slug); return; }
    if (what === 'export') { window.location.href = exportUrl(t, false); return; }
    if (what === 'export-shown') { window.location.href = exportUrl(t, true); return; }
    if (what === 'delete') {
      var text = 'Delete ' + t.name + '? ' + G.plural(t.row_count, 'row') + ' will be removed. A version is saved first.';
      if (t.pending) { text += ' Also discards ' + G.plural(t.pending, 'pending proposal') + '.'; }
      G.confirm(text, 'Delete table', function () {
        structural('/api/delete-table.php', { id: t.id }, 'Deleted table ' + t.name + '.', { go: function () { var other = D.tables.filter(function (x) { return x.id !== t.id; })[0]; return other ? tableUrl(other) : '/admin/workbook.php?id=' + WB.id; } });
      });
    }
  }
  document.addEventListener('click', function (e) {
    var m = e.target.closest('.sheet-tab__menu');
    if (m) {
      var t = tableById(m.getAttribute('data-table-id'));
      if (!t) { return; }
      openPop(m, menuHtml(tableItems(t)), t.name + ' table menu', function () {
        pop.onclick = function (ev) { var it = ev.target.closest('[data-item]'); if (it && !it.disabled) { tableAction(t, it.getAttribute('data-item'), m); } };
      });
      return;
    }
    if (e.target.closest('#sheet-tab-add')) { tabAddMenu(e.target.closest('#sheet-tab-add')); return; }
    if (e.target.closest('[data-action="new-table"]')) { newTable(); }
  });
  var tsel = $('sheet-table-select');
  if (tsel) {
    tsel.addEventListener('change', function () {
      if (tsel.value === 'new-table') { newTable(); return; }
      window.location.href = tsel.value;
    });
  }
  var activeTab = document.querySelector('.sheet-tab[aria-selected="true"]');
  if (activeTab && activeTab.scrollIntoView) { activeTab.scrollIntoView({ block: 'nearest', inline: 'nearest' }); }

  // ------------------------------------------------------------------ Share modal (§13.1)
  var share = $('sheet-share-modal');
  if (share) {
    var offBox = share.querySelector('[data-share-off]'), onBox = share.querySelector('[data-share-on]'), errP = share.querySelector('.sheet-share-error'), conf = share.querySelector('[data-share-confirm]');
    function shareErr(msg) { errP.textContent = msg || ''; errP.hidden = !msg; }
    function shareState(s) {
      offBox.hidden = !!s.active;
      onBox.hidden = !s.active;
      conf.hidden = true;
      $('sheet-share-off').hidden = false;
      if (s.active) {
        $('sheet-share-url').value = s.share_url || s.url || '';
        var exp = s.share_expires_at || s.expires_at;
        $('sheet-share-expires').textContent = 'Expires: ' + (exp ? String(exp).slice(0, 10) : 'Never');
      }
    }
    on('sheet-share-create', function (b) {
      var h = share.querySelector('input[name=share_expiry]:checked').value;
      var body = { workbook_id: WB.id };
      if (h) { body.expires_in_hours = +h; }
      b.disabled = true;
      shareErr('');
      api('POST', '/api/share-workbook.php', body).then(function (res) {
        b.disabled = false;
        if (!res.ok) { shareErr(G.errMsg(res)); return; }
        shareState(res.json.data.share);
        $('sheet-share-copy').focus();
      }, function () { b.disabled = false; shareErr('You appear to be offline.'); });
    });
    on('sheet-share-copy', function (b) {
      var url = $('sheet-share-url');
      var done = function () { b.textContent = 'Copied'; setTimeout(function () { b.textContent = 'Copy link'; }, 2000); };
      if (navigator.clipboard && navigator.clipboard.writeText) { navigator.clipboard.writeText(url.value).then(done, function () { url.select(); document.execCommand('copy'); done(); }); }
      else { url.select(); document.execCommand('copy'); done(); }
    });
    on('sheet-share-off', function (b) { b.hidden = true; conf.hidden = false; $('sheet-share-off-cancel').focus(); });
    on('sheet-share-off-cancel', function () { conf.hidden = true; $('sheet-share-off').hidden = false; $('sheet-share-off').focus(); });
    on('sheet-share-off-go', function () {
      api('POST', '/api/revoke-share.php', { workbook_id: WB.id }).then(function (res) {
        if (!res.ok) { shareErr(G.errMsg(res)); return; }
        shareState({ active: false });
        $('sheet-share-create').focus();
      });
    });
  }

  // ------------------------------------------------------------------ drawer (§10) + History tab (§8.3)
  var drawer = $('sheet-drawer');
  var lastTab = 'row';
  try { lastTab = sessionStorage.getItem('sheet.drawerTab') || 'row'; } catch (e) { /* ignore */ }
  function showTab(tab) {
    if (!drawer) { return; }
    var btn = drawer.querySelector('[role=tab][data-tab="' + tab + '"]');
    if (!btn || btn.getAttribute('aria-disabled') === 'true') { tab = 'row'; btn = drawer.querySelector('[role=tab][data-tab="row"]'); }
    drawer.setAttribute('data-drawer-tab', tab);
    drawer.querySelectorAll('[role=tab]').forEach(function (b) {
      var on = b === btn;
      b.setAttribute('aria-selected', on ? 'true' : 'false');
      b.tabIndex = on ? 0 : -1;
    });
    drawer.querySelectorAll('[data-panel]').forEach(function (p) { p.hidden = p.getAttribute('data-panel') !== tab; });
    lastTab = tab;
    try { sessionStorage.setItem('sheet.drawerTab', tab); } catch (e) { /* ignore */ }
    if (tab === 'history') { loadHistory(); }
    if (tab === 'row') { G.renderCard(); }
  }
  var historyLoaded = false;
  function loadHistory(force) {
    var list = drawer && drawer.querySelector('[data-history-list]');
    if (!list || (historyLoaded && !force)) { return; }
    historyLoaded = true;
    list.innerHTML = '<p class="sheet-muted">Loading…</p>';
    fetch('/admin/history.php?wb=' + WB.id + '&fragment=list', { credentials: 'same-origin' }).then(function (r) { return r.ok ? r.text() : Promise.reject(r); }).then(function (html) {
      list.innerHTML = html;
    }, function () { historyLoaded = false; list.innerHTML = '<p class="sheet-muted">Couldn’t load history.</p>'; });
  }
  function loadDiff(v) {
    var box = drawer.querySelector('[data-history-diff]');
    if (!box) { return; }
    drawer.querySelectorAll('[data-history-list] [data-version]').forEach(function (a) {
      if (+a.getAttribute('data-version') === v) { a.setAttribute('aria-current', 'true'); } else { a.removeAttribute('aria-current'); }
    });
    box.innerHTML = '<p class="sheet-muted">Loading…</p>';
    fetch('/admin/history.php?wb=' + WB.id + '&fragment=diff&a=' + v, { credentials: 'same-origin' }).then(function (r) { return r.ok ? r.text() : Promise.reject(r); }).then(function (html) {
      box.innerHTML = html;
      box.querySelectorAll('form').forEach(function (f) {
        var ret = f.querySelector('input[name=return]');
        if (ret) { ret.value = 'workbook'; }
      });
    }, function () { box.innerHTML = '<p class="sheet-muted">Couldn’t load this version.</p>'; });
  }
  if (drawer) {
    drawer.addEventListener('click', function (e) {
      var tab = e.target.closest('[role=tab][data-tab]');
      if (tab) { if (tab.getAttribute('aria-disabled') !== 'true') { showTab(tab.getAttribute('data-tab')); } return; }
      var item = e.target.closest('[data-history-list] a[data-version]');
      if (item) { e.preventDefault(); loadDiff(+item.getAttribute('data-version')); }
    });
    drawer.addEventListener('keydown', function (e) {
      var tab = e.target.closest('[role=tab]');
      if (!tab || (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight')) { return; }
      var tabs = Array.prototype.slice.call(drawer.querySelectorAll('[role=tab]:not([aria-disabled=true])'));
      var i = tabs.indexOf(tab), n = tabs[(i + (e.key === 'ArrowRight' ? 1 : tabs.length - 1)) % tabs.length];
      e.preventDefault();
      n.focus();
      showTab(n.getAttribute('data-tab'));
    });
    drawer.addEventListener('show.bs.offcanvas', function () { drawer.classList.toggle('offcanvas-bottom', G.isMobile()); drawer.classList.toggle('offcanvas-end', !G.isMobile()); });
  }
  function openDrawerOn(tab) {
    if (!drawer || !bs()) { return; }
    showTab(tab);
    bs().Offcanvas.getOrCreateInstance(drawer).show();
  }
  on('sheet-drawer-btn', function () { openDrawerOn(lastTab); });
  document.addEventListener('click', function (e) {
    if (e.target.closest('[data-wb-action="history"]')) { openDrawerOn('history'); return; }
    if (e.target.closest('[data-wb-action="name-version"]')) { var r = document.querySelector('[data-return-here]'); if (r) { r.value = G.pageUrl(); } }
    if (e.target.closest('[data-wb-action="trash"]') && !e.target.closest('[data-confirmed]')) { /* the ⋯ form posts; Undo is on the Home toast */ }
  });

  // ------------------------------------------------------------------ mobile ☰ Menu items (§3.2)
  document.addEventListener('click', function (e) {
    var it = e.target.closest('[data-menu-action]');
    if (!it) { return; }
    var a = it.getAttribute('data-menu-action'), t = D.table && tableById(D.table.id);
    // The sheet closes itself (data-bs-dismiss); open the follow-up after it has gone.
    setTimeout(function () {
      if (a === 'filter') { filterPop(null); }
      else if (a === 'hidden') { hiddenPop(null); }
      else if (a === 'undo') { G.undo(); }
      else if (a === 'redo') { G.redo(); }
      else if (a === 'share' && share && bs()) { bs().Modal.getOrCreateInstance(share).show(); }
      else if (a === 'history') { openDrawerOn('history'); }
      else if (a === 'table-rename' && t) { tableAction(t, 'rename', null); }
      else if (a === 'table-import' && t) { tableAction(t, 'import', null); }
      else if (a === 'table-export' && t) { tableAction(t, G.filterActive() ? 'export-shown' : 'export', null); }
      else if (a === 'table-delete' && t) { tableAction(t, 'delete', null); }
    }, 350);
  });

  window.SheetsPanels = { showTab: showTab, viewChanged: function () { closePop(true); }, reloadHistory: function () { loadHistory(true); } };
})();
