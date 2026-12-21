/* Sanctum Sheets - Agents (VISUAL-SPEC §11). Vanilla JS, no build step, no inline scripts.
 * The sentence under the level control restates the selected level. Choosing `Full control` the first time for an
 * agent opens the shared confirm modal (#sheet-confirm-modal) with the §11 copy; Cancel (or closing the modal) puts
 * the previous level back, Confirm keeps it and marks the row's form (confirm_full=1). Saving stays explicit:
 * `Save policy`. */
(function () {
  'use strict';
  var page = document.getElementById('sheet-agents');
  if (!page) { return; }
  var copy = page.getAttribute('data-full-confirm') || '';
  var modal = document.getElementById('sheet-confirm-modal');
  var go = document.getElementById('sheet-confirm-go');
  var title = document.getElementById('sheet-confirm-title');
  var text = document.getElementById('sheet-confirm-text');
  var pending = null; // {row, form, prev, ok}
  function bs() { return window.bootstrap; }
  function q(sel, root) { return root.querySelector(sel); }

  function sentence(row) {
    var checked = q('input[name="level"]:checked', row);
    var out = q('[data-policy-sentence]', row);
    if (checked && out) { out.textContent = checked.getAttribute('data-sentence') || ''; }
    if (checked) { row.setAttribute('data-level', checked.value); }
  }
  function setLevel(row, level) {
    var r = q('input[name="level"][value="' + level + '"]', row);
    if (r) { r.checked = true; }
    sentence(row);
    return r;
  }

  function askFull(row, form, prev) {
    if (!modal || !go || !bs()) {
      if (window.confirm(copy)) { q('[data-confirm-full]', form).value = '1'; row.setAttribute('data-ever-full', '1'); }
      else { setLevel(row, prev); row.__prev = prev; }
      return;
    }
    pending = { row: row, form: form, prev: prev, ok: false };
    if (title) { title.textContent = 'Give Full control?'; }
    if (text) { text.textContent = copy; }
    go.textContent = 'Give Full control';
    modal.setAttribute('data-confirm-kind', 'full-control');
    bs().Modal.getOrCreateInstance(modal).show();
  }
  if (go) {
    go.addEventListener('click', function () {
      if (!pending) { return; }
      pending.ok = true;
      q('[data-confirm-full]', pending.form).value = '1';
      pending.row.setAttribute('data-ever-full', '1');
      bs().Modal.getOrCreateInstance(modal).hide();
    });
  }
  if (modal) {
    modal.addEventListener('hide.bs.modal', function () {
      if (!pending) { return; }
      var p = pending;
      pending = null;
      if (title) { title.textContent = 'Are you sure?'; }
      if (go) { go.textContent = 'Confirm'; }
      modal.removeAttribute('data-confirm-kind');
      if (!p.ok) {
        var back = setLevel(p.row, p.prev);
        p.row.__prev = p.prev;
        if (back) { setTimeout(function () { back.focus(); }, 0); }
      }
    });
  }

  Array.prototype.forEach.call(page.querySelectorAll('article.sheet-agent'), function (row) {
    var form = q('form[data-agent-form]', row);
    row.__prev = row.getAttribute('data-level') || 'propose';
    Array.prototype.forEach.call(row.querySelectorAll('input[name="level"]'), function (r) {
      r.addEventListener('change', function () {
        if (!r.checked) { return; }
        var was = row.__prev;
        row.__prev = r.value;
        sentence(row);
        if (r.value === 'full_manage' && row.getAttribute('data-ever-full') !== '1' && q('[data-confirm-full]', form).value !== '1') {
          askFull(row, form, was);
        }
      });
    });
  });
})();
