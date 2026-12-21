/* Sanctum Sheets - CSV import mapping screen (vanilla JS, no build step, no inline scripts). VISUAL-SPEC §7.1–7.3.
 * - The file (picker or drag-and-drop, CSV/TSV only) is read client-side as base64 so Windows-1252 bytes survive.
 * - Every control change re-runs the read-only preview (POST /api/preview-csv.php, debounced 300ms) with the
 *   `columns` overrides [{index, name, type, skip}]; stale responses are dropped.
 * - The preview shows the first 20 rows; above each column `.sheet-import-col[data-index]` holds the name, the type
 *   select (append: the existing type, not editable), `Skip` and the issue line.
 * - Ambiguous dates ask ONE question for the whole file (`Dates are: Month first | Day first`, no default).
 * - `Import {n} rows` stays disabled until a fresh, importable preview exists. Import itself is the same-page PRG POST
 *   of form#sheet-import: this script only fills the hidden fields (csv_base64, filename, columns) and lets it submit.
 * Cells beginning with "=" are left alone: the server imports them as text. */
(function () {
  'use strict';
  var form = document.getElementById('sheet-import');
  if (!form) { return; }

  var mode = form.getAttribute('data-mode') || 'workbook';
  var previewUrl = form.getAttribute('data-preview-url') || '/api/preview-csv.php';
  var workbookId = form.getAttribute('data-workbook-id');
  var tableId = form.getAttribute('data-table-id');

  var fileInput = document.getElementById('sheet-import-file');
  var drop = document.getElementById('sheet-import-drop');
  var fileLabel = document.getElementById('sheet-import-filename');
  var delimSel = document.getElementById('sheet-import-delimiter');
  var encSel = document.getElementById('sheet-import-encoding');
  var encNote = document.getElementById('sheet-import-encoding-note');
  var headerBox = document.getElementById('sheet-import-header');
  var nameInput = form.querySelector('[data-import-name-default]');
  var dates = document.getElementById('sheet-import-dates');
  var errorBox = document.getElementById('sheet-import-error');
  var summary = document.getElementById('sheet-import-summary');
  var previewBox = document.getElementById('sheet-import-preview');
  var table = document.getElementById('sheet-import-table');
  var headRow = table ? table.querySelector('thead tr') : null;
  var tbody = table ? table.querySelector('tbody') : null;
  var tpl = document.getElementById('sheet-import-col-tpl');
  var submitBtn = document.getElementById('sheet-import-submit');
  var countEl = form.querySelector('[data-import-count]');
  var TYPE_LABELS = { text: 'Text', number: 'Number', date: 'Date', checkbox: 'Checkbox', single_select: 'Select' };

  var state = {
    b64: null,          // file bytes as base64 ('' for an empty file); null = no file yet
    filename: '',
    userDelim: false,   // the user picked a delimiter / encoding (else the server detects them)
    userEnc: false,
    nameEdited: false,  // the title / table name was typed by the user (stop defaulting it from the file name)
    overrides: {},      // index -> {name?, type?, skip?}
    preview: null,
    canImport: false,
    seq: 0,
    timer: null,
    submitting: false
  };

  function csrf() { var m = document.querySelector('meta[name="csrf-token"]'); return m ? m.getAttribute('content') : ''; }
  function fmt(n) { n = Number(n) || 0; try { return n.toLocaleString('en-US'); } catch (e) { return String(n); } }
  function field(name) { return form.querySelector('[data-import-field="' + name + '"]'); }
  function show(el, on) { if (el) { el.hidden = !on; } }
  function baseName(name) { return String(name || '').replace(/\.(csv|tsv|txt)$/i, '').trim(); }

  function setError(msg) {
    if (!errorBox) { return; }
    errorBox.textContent = msg || '';
    show(errorBox, !!msg);
  }

  function setCount(n) {
    if (countEl) { countEl.textContent = fmt(n); }
    if (submitBtn) {
      // `Import 1 row` reads better than `Import 1 rows`; the count stays in its own span.
      var last = submitBtn.lastChild;
      if (last && last.nodeType === 3) { last.nodeValue = Number(n) === 1 ? ' row' : ' rows'; }
    }
  }

  function nameOk() {
    return !nameInput || nameInput.value.trim() !== '';
  }

  function refreshButton() {
    if (!submitBtn) { return; }
    var ok = state.canImport && !state.timer && nameOk() && !state.submitting;
    submitBtn.disabled = !ok;
  }

  // ------------------------------------------------------------------ file intake

  function acceptable(file) {
    var n = String(file.name || '').toLowerCase();
    var t = String(file.type || '').toLowerCase();
    return /\.(csv|tsv|txt)$/.test(n) || t === 'text/csv' || t === 'text/tab-separated-values' || t === 'text/plain';
  }

  function resetForNewFile() {
    state.overrides = {};
    state.userDelim = false;
    state.userEnc = false;
    state.preview = null;
    state.canImport = false;
    if (dates) {
      Array.prototype.forEach.call(dates.querySelectorAll('input[name="date_order"]'), function (r) { r.checked = false; });
    }
  }

  function takeFile(file) {
    if (!file) { return; }
    setError('');
    if (!acceptable(file)) {
      state.b64 = null;
      state.canImport = false;
      setError('Sheets imports CSV and TSV files only.');
      refreshButton();
      return;
    }
    var reader = new FileReader();
    reader.onload = function () {
      var url = String(reader.result || '');
      var comma = url.indexOf(',');
      resetForNewFile();
      state.b64 = comma >= 0 ? url.slice(comma + 1) : '';
      state.filename = String(file.name || 'import.csv');
      if (fileLabel) {
        fileLabel.textContent = state.filename;
        show(fileLabel, true);
      }
      if (nameInput && !state.nameEdited) { nameInput.value = baseName(state.filename); }
      if (delimSel) { delimSel.disabled = false; }
      if (encSel) { encSel.disabled = false; }
      runPreview();
    };
    reader.onerror = function () { setError('This file could not be read.'); };
    reader.readAsDataURL(file);
  }

  if (fileInput) {
    fileInput.addEventListener('change', function () {
      if (fileInput.files && fileInput.files[0]) { takeFile(fileInput.files[0]); }
    });
  }
  if (drop) {
    ['dragenter', 'dragover'].forEach(function (ev) {
      drop.addEventListener(ev, function (e) { e.preventDefault(); drop.setAttribute('data-drag', '1'); });
    });
    ['dragleave', 'dragend'].forEach(function (ev) {
      drop.addEventListener(ev, function () { drop.removeAttribute('data-drag'); });
    });
    drop.addEventListener('drop', function (e) {
      e.preventDefault();
      drop.removeAttribute('data-drag');
      var files = e.dataTransfer && e.dataTransfer.files;
      if (files && files[0]) { takeFile(files[0]); }
    });
  }
  // A file dropped beside the target must not navigate away from the page.
  ['dragover', 'drop'].forEach(function (ev) {
    document.addEventListener(ev, function (e) { if (!drop || !drop.contains(e.target)) { e.preventDefault(); } });
  });

  // ------------------------------------------------------------------ preview

  function overridesList() {
    var out = [];
    Object.keys(state.overrides).forEach(function (k) {
      var o = state.overrides[k];
      var entry = { index: Number(k) };
      if (mode !== 'append') {
        if (o.name !== undefined && String(o.name).trim() !== '') { entry.name = String(o.name).trim(); }
        if (o.type) { entry.type = o.type; }
      }
      if (o.skip !== undefined) { entry.skip = !!o.skip; }
      out.push(entry);
    });
    return out;
  }

  function dateOrder() {
    if (!dates) { return null; }
    var r = dates.querySelector('input[name="date_order"]:checked');
    return r ? r.value : null;
  }

  function payload() {
    var p = { mode: mode, filename: state.filename, first_row_is_column_names: headerBox ? headerBox.checked : true };
    if (state.b64) { p.csv_base64 = state.b64; } else { p.csv = ''; }
    if (workbookId) { p.workbook_id = Number(workbookId); }
    if (tableId) { p.table_id = Number(tableId); }
    if (state.userDelim && delimSel) { p.delimiter = delimSel.value; }
    if (state.userEnc && encSel) { p.encoding = encSel.value; }
    var d = dateOrder();
    if (d) { p.date_order = d; }
    var cols = overridesList();
    if (cols.length) { p.columns = cols; }
    return p;
  }

  function schedule() {
    if (state.b64 === null) { return; }
    state.canImport = false;
    if (state.timer) { clearTimeout(state.timer); }
    state.timer = setTimeout(function () { state.timer = null; runPreview(); }, 300);
    refreshButton();
  }

  function runPreview() {
    if (state.b64 === null) { return; }
    var my = ++state.seq;
    state.canImport = false;
    refreshButton();
    form.setAttribute('aria-busy', 'true');
    fetch(previewUrl, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': csrf() },
      body: JSON.stringify(payload())
    }).then(function (res) {
      return res.json().then(function (j) { return { ok: res.ok, json: j }; }, function () { return { ok: false, json: null }; });
    }).then(function (r) {
      if (my !== state.seq) { return; }
      form.removeAttribute('aria-busy');
      var j = r.json || {};
      if (r.ok && j.success !== false) {
        var p = (j.data && j.data.preview) || j.preview;
        if (p) { applyPreview(p); return; }
      }
      failPreview(j);
    }, function () {
      if (my !== state.seq) { return; }
      form.removeAttribute('aria-busy');
      failPreview({ error: 'The preview could not be loaded. Check your connection and try again.' });
    });
  }

  function failPreview(j) {
    var msg = (j && (j.error || (j.error_object && j.error_object.message))) || 'This file could not be read.';
    var details = (j && j.error_object && j.error_object.details) || {};
    state.preview = null;
    state.canImport = false;
    setError(msg);
    setCount(details.row_count || 0);
    if (summary) { summary.textContent = ''; }
    show(previewBox, false);
    if (dates) { dates.hidden = true; dates.disabled = true; }
    refreshButton();
  }

  function applyPreview(p) {
    state.preview = p;
    setError('');
    if (delimSel && p.delimiter) { delimSel.value = p.delimiter; }
    if (encSel && p.encoding) { encSel.value = p.encoding; }
    show(encNote, !!p.windows_1252);
    if (dates) {
      dates.hidden = !p.ambiguous_dates;
      dates.disabled = !p.ambiguous_dates;
    }
    var shown = Math.min(p.rows ? p.rows.length : 0, p.row_count || 0);
    if (summary) {
      summary.textContent = fmt(p.row_count) + (p.row_count === 1 ? ' row' : ' rows')
        + (p.row_count > shown ? ' · showing the first ' + fmt(shown) : '');
    }
    setCount(p.row_count || 0);
    renderTable(p);
    state.canImport = !!p.can_import;
    refreshButton();
  }

  // ------------------------------------------------------------------ preview table + column mappers

  function makeMapper(i) {
    var node = tpl.content ? tpl.content.firstElementChild.cloneNode(true) : null;
    if (!node) { return document.createElement('div'); }
    node.setAttribute('data-index', String(i));
    var ids = { name: 'sheet-import-col-' + i + '-name', type: 'sheet-import-col-' + i + '-type', skip: 'sheet-import-col-' + i + '-skip' };
    Object.keys(ids).forEach(function (k) {
      var ctl = node.querySelector('[data-col="' + k + '"]');
      var lab = node.querySelector('[data-col-label="' + k + '"]');
      if (ctl) { ctl.id = ids[k]; }
      if (lab) {
        lab.setAttribute('for', ids[k]);
        if (k === 'name') { lab.textContent = 'Column ' + (i + 1) + ' name'; }
        if (k === 'type') { lab.textContent = 'Column ' + (i + 1) + ' type'; }
      }
    });
    var skipBox = node.querySelector('[data-col="skip"]');
    if (skipBox) { skipBox.setAttribute('aria-label', 'Skip column ' + (i + 1)); }
    return node;
  }

  function ensureHeaders(n) {
    while (headRow.children.length > n) { headRow.removeChild(headRow.lastChild); }
    while (headRow.children.length < n) {
      var th = document.createElement('th');
      th.scope = 'col';
      th.className = 'sheet-import-th';
      th.appendChild(makeMapper(headRow.children.length));
      headRow.appendChild(th);
    }
  }

  function setValue(el, v) {
    if (el && document.activeElement !== el && el.value !== v) { el.value = v; }
  }

  function fillMapper(th, c) {
    var m = th.querySelector('.sheet-import-col');
    var nameEl = m.querySelector('[data-col="name"]');
    var fixedName = m.querySelector('[data-col="fixed-name"]');
    var typeEl = m.querySelector('[data-col="type"]');
    var fixedType = m.querySelector('[data-col="fixed-type"]');
    var skipEl = m.querySelector('[data-col="skip"]');
    var skipWrap = skipEl ? skipEl.parentNode : null;
    var issue = m.querySelector('[data-col="issue"]');
    var skipped = !!c.skip || (mode === 'append' && c.status !== 'matched' && c.status !== 'skipped');
    th.setAttribute('data-skip', skipped ? '1' : '0');
    m.setAttribute('data-status', c.status || 'create');

    if (mode === 'append') {
      show(nameEl, false);
      show(typeEl, false);
      if (fixedName) { fixedName.textContent = c.name || c.header || ''; show(fixedName, true); }
      var hasTarget = c.column_id !== null && c.column_id !== undefined && c.status !== 'formula';
      if (fixedType) { fixedType.textContent = hasTarget ? (TYPE_LABELS[c.type] || c.type) : ''; show(fixedType, hasTarget); }
      show(skipWrap, hasTarget);
    } else {
      setValue(nameEl, c.name || '');
      setValue(typeEl, c.type || 'text');
      if (nameEl) { nameEl.disabled = !!c.skip; }
      if (typeEl) { typeEl.disabled = !!c.skip; }
    }
    if (skipEl) { skipEl.checked = !!c.skip; }
    if (issue) {
      issue.textContent = c.issue || '';
      show(issue, !!c.issue);
    }
  }

  function renderTable(p) {
    if (!headRow || !tbody || !tpl) { return; }
    var cols = p.columns || [];
    ensureHeaders(cols.length);
    cols.forEach(function (c, i) { fillMapper(headRow.children[i], c); });
    var skip = cols.map(function (c) {
      return !!c.skip || (mode === 'append' && c.status !== 'matched' && c.status !== 'skipped');
    });
    var frag = document.createDocumentFragment();
    (p.rows || []).forEach(function (row) {
      var tr = document.createElement('tr');
      for (var i = 0; i < cols.length; i++) {
        var td = document.createElement('td');
        var v = row[i] === undefined || row[i] === null ? '' : String(row[i]);
        td.textContent = v;
        if (v.length > 24) { td.title = v; }
        if (skip[i]) { td.setAttribute('data-skip', '1'); }
        tr.appendChild(td);
      }
      frag.appendChild(tr);
    });
    while (tbody.firstChild) { tbody.removeChild(tbody.firstChild); }
    tbody.appendChild(frag);
    show(previewBox, cols.length > 0);
  }

  // ------------------------------------------------------------------ control changes

  function colIndex(el) {
    var m = el.closest ? el.closest('.sheet-import-col') : null;
    return m ? Number(m.getAttribute('data-index')) : -1;
  }

  function override(i) {
    if (!state.overrides[i]) { state.overrides[i] = {}; }
    return state.overrides[i];
  }

  if (headRow) {
    headRow.addEventListener('change', function (e) {
      var t = e.target;
      var i = colIndex(t);
      if (i < 0) { return; }
      var kind = t.getAttribute('data-col');
      if (kind === 'name') { override(i).name = t.value; }
      else if (kind === 'type') { override(i).type = t.value; }
      else if (kind === 'skip') { override(i).skip = t.checked; }
      else { return; }
      schedule();
    });
    headRow.addEventListener('keydown', function (e) {
      // Enter in a column name commits the name (and re-previews) instead of submitting the import.
      if (e.key === 'Enter' && e.target && e.target.getAttribute('data-col') === 'name') {
        e.preventDefault();
        override(colIndex(e.target)).name = e.target.value;
        schedule();
      }
    });
  }

  if (delimSel) {
    delimSel.addEventListener('change', function () { state.userDelim = true; state.overrides = {}; schedule(); });
  }
  if (encSel) {
    encSel.addEventListener('change', function () { state.userEnc = true; schedule(); });
  }
  if (headerBox) {
    headerBox.addEventListener('change', function () { state.overrides = {}; schedule(); });
  }
  if (dates) {
    dates.addEventListener('change', function () { schedule(); });
  }
  if (nameInput) {
    nameInput.addEventListener('input', function () { state.nameEdited = true; refreshButton(); });
  }

  // ------------------------------------------------------------------ import (same-page PRG POST)

  form.addEventListener('submit', function (e) {
    if (!state.canImport || state.timer || state.b64 === null || !nameOk() || state.submitting) {
      e.preventDefault();
      return;
    }
    field('csv_base64').value = state.b64;
    field('filename').value = state.filename;
    var cols = overridesList();
    field('columns').value = cols.length ? JSON.stringify(cols) : '';
    if (delimSel) { delimSel.disabled = false; }
    if (encSel) { encSel.disabled = false; }
    state.submitting = true;
    form.setAttribute('aria-busy', 'true');
    // Disable after the submission has been collected so the button's own state never blocks it.
    setTimeout(refreshButton, 0);
  });

  refreshButton();
})();
