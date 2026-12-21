// Sanctum Sheets - public share page behaviour (VISUAL-SPEC §13.2, §5.16). No dependencies, nothing persisted.
//
// * Numbers: locale digit grouping on the stored decimal string (no rounding; no added trailing zeros).
// * Click-to-sort: each header button sorts the RENDERED rows only, cycling asc -> desc -> stored order, with
//   aria-sort on the sorted header. Empties sort last in both directions; ties keep stored order. Row numbers
//   follow the view (they are display addresses, never ids).
// * A missing or unknown ?t= is rewritten to the table actually shown (history.replaceState).
(function () {
  'use strict';

  function formatNumbers(root) {
    var nodes = root.querySelectorAll('[data-share-num]');
    var cache = {};
    for (var i = 0; i < nodes.length; i++) {
      var raw = nodes[i].getAttribute('data-share-num');
      var m = /^([+-]?)(\d*)(?:\.(\d*))?$/.exec(raw);
      if (!m) continue;
      // VISUAL-SPEC §5.16: locale grouping, stored precision, no added trailing zeros, nothing rounded.
      var fmt = cache.fmt;
      if (!fmt) {
        try {
          fmt = cache.fmt = new Intl.NumberFormat(undefined, {
            useGrouping: true, maximumFractionDigits: 20
          });
        } catch (e) {
          return;
        }
      }
      // Pass the string, not a float: Intl formats decimal strings exactly (no binary rounding).
      var s = raw.charAt(0) === '+' ? raw.slice(1) : raw;
      if (s.charAt(0) === '.' ) s = '0' + s;
      if (s.slice(0, 2) === '-.') s = '-0' + s.slice(1);
      if (s.charAt(s.length - 1) === '.') s = s.slice(0, -1);
      nodes[i].textContent = fmt.format(s);
    }
  }

  function compareKeys(type) {
    if (type === 'number' || type === 'checkbox') {
      return function (a, b) { return parseFloat(a) - parseFloat(b); };
    }
    if (type === 'date') {
      return function (a, b) { return a < b ? -1 : (a > b ? 1 : 0); };
    }
    var coll = typeof Intl !== 'undefined' && Intl.Collator ? new Intl.Collator(undefined, { sensitivity: 'base', numeric: false }) : null;
    return function (a, b) {
      if (coll) return coll.compare(a, b);
      a = a.toLowerCase(); b = b.toLowerCase();
      return a < b ? -1 : (a > b ? 1 : 0);
    };
  }

  function initSort(table) {
    var tbody = table.tBodies[0];
    if (!tbody) return;
    var headers = table.tHead ? table.tHead.rows[0].cells : [];
    var buttons = table.querySelectorAll('button.share-sort');
    var state = { col: -1, dir: 0 }; // dir: 1 asc, -1 desc, 0 stored

    function apply() {
      var rows = Array.prototype.slice.call(tbody.rows);
      var col = state.col;
      var dir = state.dir;
      var stored = function (a, b) { return (+a.getAttribute('data-share-i')) - (+b.getAttribute('data-share-i')); };
      if (dir === 0 || col < 0) {
        rows.sort(stored);
      } else {
        var th = headers[col + 1];
        var cmp = compareKeys(th.getAttribute('data-share-type'));
        var key = function (r) { return r.cells[col + 1].getAttribute('data-share-sort') || ''; };
        rows.sort(function (a, b) {
          var ka = key(a); var kb = key(b);
          if (ka === '' || kb === '') {
            if (ka === kb) return stored(a, b);
            return ka === '' ? 1 : -1; // empties last in both directions
          }
          return (cmp(ka, kb) * dir) || stored(a, b);
        });
      }
      var frag = document.createDocumentFragment();
      for (var i = 0; i < rows.length; i++) {
        rows[i].cells[0].textContent = String(i + 1);
        frag.appendChild(rows[i]);
      }
      tbody.appendChild(frag);
      for (var h = 1; h < headers.length; h++) {
        if (h === col + 1 && dir !== 0) {
          headers[h].setAttribute('aria-sort', dir === 1 ? 'ascending' : 'descending');
        } else {
          headers[h].removeAttribute('aria-sort');
        }
      }
    }

    for (var i = 0; i < buttons.length; i++) {
      buttons[i].addEventListener('click', function (ev) {
        var col = +ev.currentTarget.getAttribute('data-share-col');
        if (state.col !== col) {
          state = { col: col, dir: 1 };
        } else {
          state.dir = state.dir === 1 ? -1 : (state.dir === -1 ? 0 : 1);
        }
        apply();
      });
    }
  }

  function canonicalUrl() {
    var card = document.querySelector('[data-share-canonical]');
    if (!card || !window.history || !history.replaceState) return;
    try {
      history.replaceState(null, '', card.getAttribute('data-share-canonical'));
    } catch (e) { /* ignore */ }
  }

  function init() {
    formatNumbers(document);
    var tables = document.querySelectorAll('table.share-table');
    for (var i = 0; i < tables.length; i++) initSort(tables[i]);
    canonicalUrl();
    document.documentElement.setAttribute('data-share-ready', '1');
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
