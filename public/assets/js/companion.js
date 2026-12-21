/* Sanctum Sheets - companion chat (VISUAL-SPEC §14). An ES module, loaded only while SHEETS_COMPANION_ENABLED.
 * Boots the drawer's third tab (lazily, on first open) and the /admin/companion.php page mount.
 * Talks to /companion-bridge/api/v1/{threads,messages}.php with the browser session (+ CSRF); it never sees a key.
 * The context sent with a message is exactly the eight §2.3 keys read from #sheet-main[data-companion-context] at send
 * time - ids, versions and one boolean; never cell content, A1 addresses, column names or filter values.
 * The display name comes from the server (data-companion-name); nothing here hard-codes it. */
import { createMessageView, escapeText } from '/assets/vendor/sanctum-companion-shell/js/chat/message-view.js';

const API = '/companion-bridge/api/v1/';
const POLL_MS = 2500;
const IDLE_MS = 8000;
const MAX_BYTES = 16384;
export const CONTEXT_KEYS = ['page', 'workbook_id', 'workbook_version', 'table_id', 'row_id', 'column_id', 'filter_active', 'focused_proposal_id'];
const WORKBOOK_KEYS = ['workbook_id', 'workbook_version', 'table_id', 'row_id', 'column_id', 'focused_proposal_id'];
export const PROPOSAL_CHIP = '± Cells sent to Proposals → Review';

function csrfToken() {
  const m = document.querySelector('meta[name="csrf-token"]');
  return m ? m.getAttribute('content') || '' : '';
}

async function api(path, { method = 'GET', body = null, params = null } = {}) {
  let url = API + path;
  if (params) { url += '?' + new URLSearchParams(params).toString(); }
  const headers = { Accept: 'application/json' };
  if (body) { headers['Content-Type'] = 'application/json'; }
  if (method !== 'GET') { headers['X-CSRF-Token'] = csrfToken(); }
  const res = await fetch(url, { method, headers, credentials: 'same-origin', body: body ? JSON.stringify(body) : null });
  let data = null;
  try { data = await res.json(); } catch (e) { data = null; }
  if (!res.ok || !data || data.success === false) {
    const err = new Error((data && data.error) || ('HTTP ' + res.status));
    err.status = res.status;
    throw err;
  }
  return data.data || {};
}

/** The §2.3 context from the page: exactly the eight locked keys, absent ones null, so nothing else can ride along. */
export function currentContext() {
  let raw = {};
  try { raw = JSON.parse((document.getElementById('sheet-main') || { getAttribute: () => '{}' }).getAttribute('data-companion-context') || '{}') || {}; } catch (e) { raw = {}; }
  const out = {};
  CONTEXT_KEYS.forEach((k) => { out[k] = raw[k] === undefined ? null : raw[k]; });
  out.filter_active = out.filter_active === true;
  return out;
}

function expandHref() {
  return '/admin/companion.php?ctx=' + encodeURIComponent(JSON.stringify(currentContext()));
}

const bubble = () => document.querySelector('.sheet-companion-bubble');
const drawerEl = () => document.getElementById('sheet-drawer');

export function createCompanionChat(mount, { name = '', mode = 'page' } = {}) {
  const safe = escapeText(name);
  mount.innerHTML = `
    <div class="companion-shell companion-shell--${mode}">
      <div class="companion-toolbar"><span class="companion-brand">${safe}</span>
        <span class="sheet-companion-tools">
          <button type="button" data-companion-new>New conversation</button>
          ${mode === 'drawer' ? '<a class="btn btn-sm btn-outline-secondary sheet-companion-expand" data-companion-expand href="/admin/companion.php"><span aria-hidden="true">⤢</span> Expand</a>' : ''}
        </span></div>
      <div class="companion-status" role="status" aria-live="polite"></div>
      <div class="companion-messages" role="log" aria-relevant="additions" aria-label="Conversation with ${safe}"></div>
      <form class="companion-composer">
        <div class="companion-context sanctum-hidden"><label><input type="checkbox" checked data-companion-ctx>
          <span data-companion-ctx-label></span></label></div>
        <label class="visually-hidden" for="companion-input-${mode}">Message</label>
        <textarea id="companion-input-${mode}" rows="1" maxlength="${MAX_BYTES}" placeholder="Message ${safe}…"></textarea>
        <button type="submit" disabled>Send</button>
      </form>
    </div>`;
  const statusEl = mount.querySelector('.companion-status');
  const messagesEl = mount.querySelector('.companion-messages');
  const form = mount.querySelector('form');
  const input = form.querySelector('textarea');
  const send = form.querySelector('button[type="submit"]');
  const ctxBox = mount.querySelector('.companion-context');
  const ctxCheck = mount.querySelector('[data-companion-ctx]');
  const expand = mount.querySelector('[data-companion-expand]');
  const view = createMessageView({ messagesEl, useMarkdown: true });
  const state = { threadId: null, lastId: 0, timer: null, waiting: false, seen: new Set(), failures: 0, lastSent: null };

  function status(text, cls) { statusEl.textContent = text || ''; statusEl.className = 'companion-status' + (cls ? ' ' + cls : ''); }

  function refreshContext() {
    const c = currentContext();
    const label = ctxBox.querySelector('[data-companion-ctx-label]');
    if (c.workbook_id) {
      label.textContent = 'Include open workbook' + (c.workbook_version ? ' (v' + c.workbook_version + ')' : '');
      ctxBox.classList.remove('sanctum-hidden');
    } else {
      ctxBox.classList.add('sanctum-hidden');
    }
    return c;
  }

  function chip(el, text, href) {
    const c = document.createElement(href ? 'a' : 'span');
    c.className = 'companion-msg-chip';
    c.textContent = text;
    if (href) { c.href = href; c.setAttribute('data-companion-proposal', ''); }
    el.appendChild(c);
  }

  function render(m) {
    if (state.seen.has(m.id)) { return; }
    state.seen.add(m.id);
    state.lastId = Math.max(state.lastId, m.id);
    const el = view.append({ role: m.direction === 'in' ? 'user' : 'assistant', text: m.body, id: m.id });
    if (m.direction === 'in' && m.workbook) { chip(el, '▦ ' + (m.workbook.title || ('Workbook #' + m.workbook.id)), null); }
    if (m.direction === 'out' && m.proposal) { chip(el, PROPOSAL_CHIP, '/admin/proposals.php'); }
    if (m.direction === 'out') {
      state.waiting = false;
      status('');
      const b = bubble();
      const d = drawerEl();
      if (b && mode === 'drawer' && !(d && d.classList.contains('show') && d.getAttribute('data-drawer-tab') === 'companion')) {
        b.setAttribute('data-attention', '1');
      }
    }
  }

  function schedule() {
    clearTimeout(state.timer);
    const base = state.waiting ? POLL_MS : IDLE_MS;
    state.timer = setTimeout(poll, Math.min(30000, base * (1 + state.failures)));
  }

  async function poll() {
    clearTimeout(state.timer);
    state.timer = null;
    if (!state.threadId || document.hidden) { schedule(); return; }
    try {
      const d = await api('messages.php', { params: { thread_id: state.threadId, after_id: String(state.lastId) } });
      state.failures = 0;
      (d.messages || []).forEach(render);
      if (state.waiting) { status(name + ' is thinking…', 'is-busy'); }
    } catch (e) {
      state.failures++;
      status('Connection problem — retrying…', 'is-offline');
    }
    schedule();
  }

  async function load() {
    try {
      const t = await api('threads.php');
      if ((t.threads || []).length) {
        state.threadId = t.threads[0].id;
        const d = await api('messages.php', { params: { thread_id: state.threadId } });
        (d.messages || []).forEach(render);
        const open = (d.messages || []).filter((m) => m.direction === 'in' && (m.status === 'pending' || m.status === 'acked'));
        state.waiting = open.length > 0;
      }
      if (!state.seen.size) {
        view.append({ role: 'system', text: 'Ask ' + name + ' about this workbook, or anything in your sheets.' });
      }
      send.disabled = input.value.trim() === '';
      refreshContext();
      schedule();
    } catch (e) {
      status(e.status === 503 ? name + ' is not enabled.' : 'Could not reach ' + name + '.', 'is-offline');
    }
  }

  input.addEventListener('input', () => { send.disabled = input.value.trim() === ''; });
  input.addEventListener('focus', refreshContext);
  input.addEventListener('keydown', (e) => {
    if (e.key === 'Enter' && (e.metaKey || e.ctrlKey)) { e.preventDefault(); form.requestSubmit(); }
  });
  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const text = input.value.trim();
    if (!text) { return; }
    if (new Blob([text]).size > MAX_BYTES) { status('Message is too long (max 16 KB).', 'is-offline'); return; }
    send.disabled = true;
    const ctx = refreshContext();
    if (!ctxCheck.checked) {
      WORKBOOK_KEYS.forEach((k) => { ctx[k] = null; });
      ctx.filter_active = false;
    }
    const body = { body: text, context: ctx };
    if (state.threadId) { body.thread_id = state.threadId; }
    state.lastSent = ctx;
    try {
      const d = await api('messages.php', { method: 'POST', body });
      state.threadId = d.thread_id;
      input.value = '';
      state.waiting = true;
      render(d.message);
      status(name + ' is thinking…', 'is-busy');
      schedule();
    } catch (err) {
      status(err.status === 429 ? 'Too many messages. Please slow down.' : (err.message || 'Send failed.'), 'is-offline');
      send.disabled = false;
    }
  });
  mount.querySelector('[data-companion-new]').addEventListener('click', async () => {
    try {
      const d = await api('threads.php', { method: 'POST', body: {} });
      state.threadId = d.thread.id; state.lastId = 0; state.seen.clear(); state.waiting = false;
      view.clear(); status('');
    } catch (err) { status(err.message, 'is-offline'); }
  });
  if (expand) {
    // ⤢ Expand → /admin/companion.php?ctx= (URL-encoded §2.3 context, read at click time).
    const sync = () => { expand.href = expandHref(); };
    expand.addEventListener('focus', sync);
    expand.addEventListener('mouseenter', sync);
    expand.addEventListener('click', sync);
  }
  document.addEventListener('visibilitychange', () => { if (!document.hidden && state.threadId) { poll(); } });
  load();
  return { state, poll, focus: () => input.focus() };
}

// ------------------------------------------------------------------ boot

const chats = new Map();

function bootMount(el) {
  if (!el || chats.has(el)) { return chats.get(el); }
  el.dataset.companionBooted = '1';
  const chat = createCompanionChat(el, { name: el.getAttribute('data-companion-name') || '', mode: el.getAttribute('data-companion-mode') || 'drawer' });
  chats.set(el, chat);
  return chat;
}

function isMobile() { return window.matchMedia('(max-width: 767.98px)').matches; }

/** Select a drawer tab on pages without grid-panels.js (Home / Proposals / Agents / Settings: only the companion is live). */
function showTab(drawer, tab) {
  const btn = drawer.querySelector('[role=tab][data-tab="' + tab + '"]');
  if (!btn || btn.getAttribute('aria-disabled') === 'true') { return false; }
  drawer.setAttribute('data-drawer-tab', tab);
  drawer.querySelectorAll('[role=tab]').forEach((b) => {
    const on = b === btn;
    b.setAttribute('aria-selected', on ? 'true' : 'false');
    b.tabIndex = on ? 0 : -1;
  });
  drawer.querySelectorAll('[data-panel]').forEach((p) => { p.hidden = p.getAttribute('data-panel') !== tab; });
  return true;
}

function companionTabLive(drawer) {
  const t = drawer && drawer.querySelector('[role=tab][data-tab="companion"]');
  return !!t && t.getAttribute('aria-disabled') !== 'true';
}

/** Open the drawer on the companion tab (bubble, `/`); falls back to the companion page where there is no drawer. */
export function openCompanion() {
  const page = document.querySelector('[data-companion-mode="page"][data-companion-mount]');
  if (page) { const c = bootMount(page); if (c) { c.focus(); } return; }
  const drawer = drawerEl();
  if (!drawer || !companionTabLive(drawer) || !window.bootstrap) { window.location.href = expandHref(); return; }
  if (window.SheetsPanels && typeof window.SheetsPanels.showTab === 'function') { window.SheetsPanels.showTab('companion'); }
  else { showTab(drawer, 'companion'); }
  const b = bubble();
  if (b) { b.setAttribute('data-attention', '0'); }
  const chat = bootMount(drawer.querySelector('[data-companion-mount]'));
  window.bootstrap.Offcanvas.getOrCreateInstance(drawer).show();
  if (chat) { setTimeout(() => chat.focus(), 350); }
}

function boot() {
  document.querySelectorAll('[data-companion-mount][data-companion-mode="page"]').forEach(bootMount);
  const drawer = drawerEl();
  const b = bubble();
  if (b) { b.addEventListener('click', (e) => { e.preventDefault(); openCompanion(); }); }
  if (drawer && companionTabLive(drawer)) {
    const mountIn = drawer.querySelector('[data-companion-mount]');
    const ownTabs = !window.SheetsPanels;
    drawer.addEventListener('click', (e) => {
      const tab = e.target.closest('[role=tab][data-tab]');
      if (!tab || tab.getAttribute('aria-disabled') === 'true') { return; }
      if (ownTabs) { showTab(drawer, tab.getAttribute('data-tab')); }
      if (tab.getAttribute('data-tab') === 'companion') { bootMount(mountIn); if (b) { b.setAttribute('data-attention', '0'); } }
    });
    if (ownTabs) {
      // grid-panels.js does this on the workbook page; here the drawer is a bottom sheet below 768px (§3).
      drawer.addEventListener('show.bs.offcanvas', () => { drawer.classList.toggle('offcanvas-bottom', isMobile()); drawer.classList.toggle('offcanvas-end', !isMobile()); });
    }
    drawer.addEventListener('shown.bs.offcanvas', () => {
      if (drawer.getAttribute('data-drawer-tab') === 'companion') { bootMount(mountIn); if (b) { b.setAttribute('data-attention', '0'); } }
    });
  }
  window.SheetsCompanion = { open: openCompanion, context: currentContext };
}

if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', boot); } else { boot(); }
