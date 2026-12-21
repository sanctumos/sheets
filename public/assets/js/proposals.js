/* Sanctum Sheets - Proposals inbox (VISUAL-SPEC §9, §17). Vanilla JS, no build step, no inline scripts.
 * One card at a time (§9.4: no bulk anything):
 * - Accept (POST proposals.php action=accept) applies the patch as you, collapses the card and shows an Undo toast
 *   whose Undo restores the pre-accept revision (action=undo_accept). Sibling cards on the same row go stale in place.
 * - Reject is immediate; its Undo toast offers Undo (action=undo_reject → the card comes back) and an optional one-line
 *   "Tell {agent} why" (action=note → review_note).
 * - A 409 re-renders the card in place from the server's HTML (stale → Accept disabled; Edit & Accept stays enabled).
 * - `Show all {n}` unclamps a long diff (12 lines).
 * - Keyboard: J / K move focus between cards; on the focused card only A Accept, E Edit & Accept, R Reject. Ignored while
 *   typing, with a modifier, or while an overlay is open. */
(function () {
  'use strict';
  var queue = document.getElementById('sheet-proposal-queue');
  if (!queue) { return; }
  var countEl = document.querySelector('[data-proposals-count]');
  var empty = document.querySelector('[data-empty="proposals"]');
  var keysHint = document.querySelector('[data-proposals-keys]');

  function csrf() { var m = document.querySelector('meta[name="csrf-token"]'); return m ? m.getAttribute('content') : ''; }
  function typing(el) { return !!el && (/^(TEXTAREA|INPUT|SELECT)$/.test(el.tagName) || el.isContentEditable); }
  function overlayOpen() { return document.body.getAttribute('data-sheet-overlay') === 'open'; }
  function reduceMotion() { return window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches; }
  function cards() { return Array.prototype.slice.call(queue.querySelectorAll('article.sheet-proposal')); }
  function q(sel, root) { return (root || document).querySelector(sel); }

  // ------------------------------------------------------------------ POST to the page (one proposal per request)
  function post(fields) {
    var body = new URLSearchParams();
    Object.keys(fields).forEach(function (k) { body.append(k, String(fields[k])); });
    body.append('csrf_token', csrf());
    return fetch('/admin/proposals.php', {
      method: 'POST', credentials: 'same-origin', body: body,
      headers: { Accept: 'application/json', 'X-CSRF-Token': csrf() }
    }).then(function (res) {
      return res.json().catch(function () { return null; }).then(function (data) {
        return { ok: res.ok && !!data && data.success === true, status: res.status, data: data || {}, error: (data && data.error) || ('HTTP ' + res.status) };
      });
    }, function () { return { ok: false, status: 0, data: {}, error: 'Network error. Check your connection.' }; });
  }

  // ------------------------------------------------------------------ toast (#sheet-toast): one at a time
  var toastTimer = null;
  /** opts: {undo: fn, note: {label, submit: fn(text)}, ms} */
  function toast(message, opts) {
    opts = opts || {};
    var host = document.getElementById('sheet-toast');
    if (!host) { return; }
    clearTimeout(toastTimer);
    host.textContent = '';
    var t = document.createElement('div');
    t.className = 'sheet-toast';
    t.setAttribute('role', 'status');
    t.setAttribute('data-toast', '');
    var msg = document.createElement('span');
    msg.className = 'sheet-toast__msg';
    msg.textContent = message;
    t.appendChild(msg);
    function close() { clearTimeout(toastTimer); if (t.parentNode) { t.parentNode.removeChild(t); } }
    if (opts.undo) {
      var b = document.createElement('button');
      b.type = 'button';
      b.className = 'btn btn-link btn-sm sheet-toast__undo';
      b.textContent = 'Undo';
      b.setAttribute('data-toast-undo', '');
      b.addEventListener('click', function () { close(); opts.undo(); });
      t.appendChild(b);
    }
    if (opts.note) {
      var f = document.createElement('form');
      f.className = 'sheet-toast__note';
      f.setAttribute('data-toast-note', '');
      var id = 'sheet-toast-note-' + Date.now();
      var lab = document.createElement('label');
      lab.className = 'visually-hidden';
      lab.setAttribute('for', id);
      lab.textContent = opts.note.label;
      var inp = document.createElement('input');
      inp.type = 'text';
      inp.id = id;
      inp.name = 'review_note';
      inp.maxLength = 2000;
      inp.autocomplete = 'off';
      inp.className = 'form-control form-control-sm sheet-toast__note-input';
      inp.placeholder = opts.note.label;
      var send = document.createElement('button');
      send.type = 'submit';
      send.className = 'btn btn-outline-secondary btn-sm';
      send.textContent = 'Send';
      f.appendChild(lab);
      f.appendChild(inp);
      f.appendChild(send);
      f.addEventListener('submit', function (e) {
        e.preventDefault();
        var text = inp.value.trim();
        if (!text) { inp.focus(); return; }
        close();
        opts.note.submit(text);
      });
      t.appendChild(f);
    }
    var x = document.createElement('button');
    x.type = 'button';
    x.className = 'btn-close btn-sm ms-1';
    x.setAttribute('aria-label', 'Dismiss');
    x.addEventListener('click', close);
    t.appendChild(x);
    host.appendChild(t);
    toastTimer = setTimeout(close, opts.ms || 8000);
    t.addEventListener('focusin', function () { clearTimeout(toastTimer); });
    t.addEventListener('mouseenter', function () { clearTimeout(toastTimer); });
  }

  // ------------------------------------------------------------------ count, badge, empty state
  function badgeCount() {
    var b = document.querySelector('[data-proposals-badge]');
    return b && !b.hidden ? (parseInt(b.textContent, 10) || 0) : 0;
  }
  function adjustCounts(delta) {
    var n = cards().length;
    var total = Math.max(0, (parseInt(countEl ? countEl.textContent : '0', 10) || 0) + delta);
    if (countEl) { countEl.textContent = total + ' waiting'; }
    if (empty) { empty.hidden = total > 0; }
    if (keysHint) { keysHint.hidden = n === 0; }
    if (window.SheetsShell && window.SheetsShell.applyProposalCount) { window.SheetsShell.applyProposalCount(Math.max(0, badgeCount() + delta)); }
  }

  // ------------------------------------------------------------------ `Show all {n}`
  function wireClamp(card) {
    var btn = q('[data-show-all]', card);
    if (!btn) { return; }
    var label = btn.textContent;
    btn.addEventListener('click', function () {
      var open = btn.getAttribute('aria-expanded') !== 'true';
      card.querySelectorAll('tr[data-clamped]').forEach(function (tr) { tr.hidden = !open; });
      btn.setAttribute('aria-expanded', open ? 'true' : 'false');
      btn.textContent = open ? 'Show less' : label;
    });
  }

  // ------------------------------------------------------------------ stale in place (§9.3)
  function markStale(card, why) {
    card.setAttribute('data-stale', '1');
    var line = q('[data-stale-line]', card);
    if (line) { q('[data-stale-text]', line).textContent = why; line.hidden = false; }
    var accept = q('[data-proposal-action="accept"]', card);
    if (accept) { accept.disabled = true; accept.title = why + '. Use Edit & Accept to review it against the current row.'; }
  }
  function replaceCard(card, html) {
    if (!html) { collapse(card); adjustCounts(-1); return null; }
    var tpl = document.createElement('template');
    tpl.innerHTML = html.trim();
    var fresh = tpl.content.firstElementChild;
    if (!fresh) { return null; }
    card.replaceWith(fresh);
    wire(fresh);
    return fresh;
  }

  // ------------------------------------------------------------------ collapse (no motion when reduced)
  function collapse(card, then) {
    var next = card.nextElementSibling || card.previousElementSibling;
    var hadFocus = card.contains(document.activeElement);
    var done = function () {
      if (card.parentNode) { card.parentNode.removeChild(card); }
      if (hadFocus && next && next.matches && next.matches('article.sheet-proposal')) { next.focus(); }
      if (then) { then(); }
    };
    if (reduceMotion()) { done(); return; }
    card.style.maxHeight = card.offsetHeight + 'px';
    card.setAttribute('data-collapsing', '1');
    requestAnimationFrame(function () { card.style.maxHeight = '0px'; });
    setTimeout(done, 200);
  }
  function showError(card, text) {
    var el = q('[data-proposal-error]', card);
    if (el) { el.textContent = text || ''; el.hidden = !text; }
  }
  function busy(card, on) { card.setAttribute('aria-busy', on ? 'true' : 'false'); }

  // ------------------------------------------------------------------ Accept
  function accept(card) {
    var btn = q('[data-proposal-action="accept"]', card);
    if (!btn || btn.disabled || card.getAttribute('aria-busy') === 'true') { return; }
    var id = card.getAttribute('data-proposal-id');
    var rowId = card.getAttribute('data-row-id');
    busy(card, true);
    showError(card, '');
    post({ action: 'accept', id: id }).then(function (r) {
      busy(card, false);
      if (!r.ok) {
        if (r.status === 409 && typeof r.data.html === 'string') {
          var fresh = replaceCard(card, r.data.html);
          if (fresh) { if (r.data.code !== 'proposal.stale') { showError(fresh, r.error); } fresh.focus(); }
          return;
        }
        showError(card, r.error);
        return;
      }
      var d = r.data;
      if (rowId) {
        cards().forEach(function (c) {
          if (c !== card && c.getAttribute('data-row-id') === rowId) {
            markStale(c, 'Row changed since this proposal (v' + c.getAttribute('data-base-version') + ' → v' + d.row.version + ')');
          }
        });
      }
      collapse(card, function () { adjustCounts(-1); });
      toast(d.summary + '.', {
        undo: d.undo_version ? function () {
          post({ action: 'undo_accept', workbook_id: d.workbook.id, version: d.undo_version, expected_version: d.workbook.version }).then(function (u) {
            toast(u.ok ? 'Restored v' + d.undo_version + ' as v' + u.data.workbook.version + '.' : 'Not undone: ' + u.error);
          });
        } : null
      });
    });
  }

  // ------------------------------------------------------------------ Reject (+ Undo, "Tell {agent} why")
  function reject(card) {
    if (card.getAttribute('aria-busy') === 'true') { return; }
    var id = card.getAttribute('data-proposal-id');
    var agent = card.getAttribute('data-agent') || 'the agent';
    busy(card, true);
    showError(card, '');
    post({ action: 'reject', id: id }).then(function (r) {
      busy(card, false);
      if (!r.ok) {
        if (r.status === 409 && typeof r.data.html === 'string') { replaceCard(card, r.data.html); return; }
        showError(card, r.error);
        return;
      }
      var placeholder = document.createComment('proposal-' + id);
      card.parentNode.insertBefore(placeholder, card);
      collapse(card, function () { adjustCounts(-1); });
      var undo = function () {
          post({ action: 'undo_reject', id: id }).then(function (u) {
            if (!u.ok || !u.data.html) { toast('Not undone: ' + u.error); if (placeholder.parentNode) { placeholder.parentNode.removeChild(placeholder); } return; }
            var tpl = document.createElement('template');
            tpl.innerHTML = u.data.html.trim();
            var fresh = tpl.content.firstElementChild;
            if (placeholder.parentNode && fresh) { placeholder.parentNode.replaceChild(fresh, placeholder); wire(fresh); fresh.focus(); adjustCounts(1); }
            toast('Back in the queue.');
          });
      };
      toast('Rejected ' + agent + '’s proposal.', {
        ms: 30000,
        undo: undo,
        note: {
          label: 'Tell ' + agent + ' why',
          submit: function (text) {
            post({ action: 'note', id: id, review_note: text }).then(function (n) {
              // Undo stays available (it also clears the note).
              toast(n.ok ? 'Sent to ' + agent + '.' : 'Not sent: ' + n.error, { undo: undo, ms: 15000 });
            });
          }
        }
      });
    });
  }

  // ------------------------------------------------------------------ wiring + keyboard (§17)
  function wire(card) {
    wireClamp(card);
    card.addEventListener('focusin', function () {
      if (window.SheetsShell) { window.SheetsShell.setContext({ focused_proposal_id: Number(card.getAttribute('data-proposal-id')) }); }
    });
  }
  queue.addEventListener('click', function (e) {
    var b = e.target.closest('[data-proposal-action]');
    if (!b) { return; }
    var card = b.closest('article.sheet-proposal');
    var what = b.getAttribute('data-proposal-action');
    if (what === 'accept') { e.preventDefault(); accept(card); }
    if (what === 'reject') { e.preventDefault(); reject(card); }
  });
  document.addEventListener('keydown', function (e) {
    if (e.metaKey || e.ctrlKey || e.altKey || e.defaultPrevented || typing(document.activeElement) || overlayOpen()) { return; }
    var k = (e.key || '').toLowerCase();
    if (['j', 'k', 'a', 'e', 'r'].indexOf(k) < 0) { return; }
    var all = cards();
    if (!all.length) { return; }
    var current = document.activeElement && document.activeElement.closest ? document.activeElement.closest('article.sheet-proposal') : null;
    if (k === 'j' || k === 'k') {
      e.preventDefault();
      var i = current ? all.indexOf(current) : -1;
      var next = k === 'j' ? Math.min(all.length - 1, i + 1) : Math.max(0, i < 0 ? 0 : i - 1);
      all[next].focus();
      all[next].scrollIntoView({ block: 'nearest' });
      return;
    }
    if (!current) { return; }
    e.preventDefault();
    if (k === 'a') { accept(current); }
    else if (k === 'r') { reject(current); }
    else if (k === 'e') { var link = q('[data-proposal-action="edit"]', current); if (link) { window.location.href = link.href; } }
  });
  cards().forEach(wire);
})();
