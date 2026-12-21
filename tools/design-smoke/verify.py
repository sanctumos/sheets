#!/usr/bin/env python3
"""Sanctum Sheets — release smoke (P6-2): full-app 4-skin Python Playwright E2E + visual smoke. One entrypoint.

Run:  python3 tools/design-smoke/verify.py [--matrix-only | --helpers-only]
      (or /root/projects/sanctum-tasks/.venv/bin/python tools/design-smoke/verify.py)

Phase 1 — focused helpers, run as child processes (each seeds its own temp DB and kills its own `php -S` in `finally`):
  verify_shell.py · verify_workspace.py · verify_proposals.py · verify_share.py · verify_companion.py
  Their check counts are summed; any failure fails this script.

Phase 2 — the release matrix (this file): skins hey / ledger / brutalist / obsidian × 1280×800 and 390×844.
  Each pass starts `php -S 127.0.0.1:<free port> -t public` as a child, seeds a temp SQLite DB (SHEETS_DB_PATH) and
  kills the server in `finally` — no listener is left behind and db/sheets.db is never written.
  Each skin is applied as the *site default* through Settings (so login carries it too); each viewport then signs in
  from a fresh browser context.

  2a. Companion OFF (the shipped default; SHEETS_COMPANION_* stripped from the env). Per skin × viewport:
      Login · Home (no #sheet-trash, no bubble) · Search ⌘K / ⌕ (workbook hit + row hit → opens the cell) ·
      always-editable grid (no Edit button; select, type, save — the record card on mobile; formula read-only;
      footer) · personal Filter / Sort / Hide (URL + localStorage, the workbook version never moves, Export CSV still
      has every column) · drawer exactly Row · History · "Companion is off" · /admin/history.php compare ·
      Export CSV (download) · `+ New workbook` → Untitled + Table 1 + Name + one empty row → rename → ⋯ Move to Trash
      → Home Trash (Restore / Delete forever) → Restore → Trash → Delete forever (Trash gone again) ·
      Import CSV one-screen mapper → import · Proposals inbox → Edit & Accept → Save & Accept · Agents ·
      Settings Appearance / Share Links / Webhooks · Share modal ("every column") → Create link → public /share.php
      (skinless, every column) → Turn off (404) · /admin/companion.php 404 · Sign out.
  2b. Companion ON (SHEETS_COMPANION_ENABLED=1, SHEETS_COMPANION_NAME=Zephyr). Per skin × viewport: bubble
      "Ask Zephyr" on Home / Proposals / Agents / Settings only; none on the grid / import / history; hidden while
      ⌘K or the drawer is open; drawer third tab = Zephyr with the chat mounted; /admin/companion.php chat column;
      the shipped default name never appears in markup.

  Every surface fails closed on: HTTP ≥ 500 (any response), non-200 page loads, console errors / page errors,
  blank pages, third-party requests and horizontal overflow > 0px. Every screenshot must be non-blank.

Screenshots: build/design-smoke/{surface}-{skin}-{desktop|mobile}.png (plus the helpers' own shots).
Exit 0 only when every check in both phases passed. Visual review (E) is a human gate and is NOT asserted here.
"""
from __future__ import annotations

import argparse
import json
import os
import re
import secrets
import shutil
import subprocess
import sys
import tempfile
import time
from pathlib import Path

from playwright.sync_api import BrowserContext, Page, sync_playwright

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))
from verify_shell import ADMIN_PASS, ADMIN_USER, OUT, PUBLIC, ROOT, Smoke, free_port, php, wait_for  # noqa: E402

SKINS = ["hey", "ledger", "brutalist", "obsidian"]
VIEWPORTS = {"desktop": {"width": 1280, "height": 800}, "mobile": {"width": 390, "height": 844}}
HELPERS = ["verify_shell.py", "verify_workspace.py", "verify_proposals.py", "verify_share.py", "verify_companion.py"]
COMPANION = "Zephyr"
EVERY_COLUMN = "Everyone with the link sees <strong>every column</strong>."
SHARE_404 = "This link isn't available. It may have expired or been turned off."
IMPORT_CSV = "Vendor,Region,Spend\nAcme,North,1200\nBirch,South,850\nCobalt,North,430\n"

OFF_SURFACES = ("login", "home", "search", "grid", "grid-view", "drawer-row", "drawer-history", "history", "new-workbook",
                "home-trash", "import", "proposals", "edit-accept", "agents", "settings", "settings-share",
                "settings-webhooks", "share-modal", "share-public")
ON_SURFACES = ("companion-home", "companion-drawer", "companion-grid", "companion-page")

SEED_PHP = r"""
require $argv[1] . '/public/includes/workbooks.php';
require_once $argv[1] . '/public/includes/proposals.php';
$db = sheetsGetDb();
$admin = sheetsGetUserById((int)$db->query("SELECT id FROM users WHERE username = 'mark'")->fetchColumn(), $db);
$scout = sheetsGetUserById(sheetsCreateUser(['username' => 'scout', 'display_name' => 'Scout', 'email' => 'scout@example.invalid', 'account_type' => 'agent'], $db)['id'], $db);
$made = sheetsCreateWorkbookForUi($admin['id'], 'Q4 pipeline', $db);
$wb = $made['workbook']['id'];
$t = $made['table']['id'];
$v = fn () => sheetsRequireWorkbook($wb, false, $db)['version'];
sheetsUpdateTable($t, ['name' => 'Deals', 'expected_version' => $v()], $admin['id'], $db);
$cols = ['name' => $made['column']['id']];
foreach ([['Stage', 'single_select', ['options' => [['label' => 'Won', 'slot' => 3], ['label' => 'Lost', 'slot' => 1], ['label' => 'Open', 'slot' => 5]]]],
          ['Amount', 'number', ['footer' => 'sum']], ['Probability', 'number', []], ['Close', 'date', []]] as [$n, $ty, $x]) {
    $cols[strtolower($n)] = sheetsCreateColumn($t, ['name' => $n, 'col_type' => $ty, 'expected_version' => $v()] + $x, $admin['id'], $db)['column']['id'];
}
sheetsUpdateRow($made['row']['id'], ['cells' => ['name' => 'Acme renewal', 'stage' => 'Won', 'amount' => '12000', 'probability' => '1', 'close' => '2026-11-30'], 'expected_version' => 1], $admin['id'], $db);
sheetsCreateRow($t, ['cells' => ['name' => 'Birch & Co', 'stage' => 'Lost', 'amount' => '3400', 'probability' => '0.2', 'close' => '2026-12-02']], $admin['id'], $db);
$cobalt = sheetsCreateRow($t, ['cells' => ['name' => 'Cobalt expansion', 'stage' => 'Won', 'amount' => '4200', 'probability' => '0.5', 'close' => '2026-12-18']], $admin['id'], $db);
$cols['weighted'] = sheetsCreateColumn($t, ['name' => 'Weighted', 'col_type' => 'number', 'formula' => '= [Amount] * [Probability]', 'expected_version' => $v()], $admin['id'], $db)['column']['id'];
sheetsSnapshotWorkbook($wb, ['change_summary' => 'Kickoff numbers'], $admin['id'], $db);
$contacts = sheetsCreateTable($wb, ['name' => 'Contacts', 'expected_version' => $v()], $admin['id'], $db)['table'];
sheetsCreateColumn($contacts['id'], ['name' => 'Person', 'expected_version' => $v()], $admin['id'], $db);
sheetsCreateRow($contacts['id'], ['cells' => ['person' => 'Priya']], $admin['id'], $db);
sheetsSnapshotWorkbook($wb, ['change_summary' => 'Added contacts'], $admin['id'], $db);
// One open deal + one pending ± Cells proposal per skin × viewport walk (Edit & Accept consumes one each).
$props = [];
foreach (json_decode($argv[2], true) as $i => $key) {
    $row = sheetsCreateRow($t, ['cells' => ['name' => "Deal $key", 'stage' => 'Open', 'amount' => (string)(1000 + $i * 100), 'probability' => '0.25']], $admin['id'], $db);
    $row = sheetsRequireRow($row['id'], $db);
    $p = sheetsSubmitProposal($scout, ['proposal_type' => 'cell_patch', 'workbook_id' => $wb, 'table_id' => $t, 'row_id' => $row['id'],
        'base_version' => $row['version'], 'cells' => ['amount' => (string)(5000 + $i)], 'rationale' => "Updated quote ($key)"], $db);
    $props[$key] = ['proposal' => $p['id'], 'row' => $row['id'], 'amount' => (string)(5000 + $i)];
}
$cs = [];
foreach (sheetsListColumns($t, $db) as $c) { $cs[] = ['id' => $c['id'], 'slug' => $c['slug'], 'name' => $c['name']]; }
echo json_encode(['workbook' => $wb, 'table' => $t, 'table_slug' => sheetsRequireTable($t, $db)['slug'], 'cols' => $cols, 'columns' => $cs, 'cobalt' => $cobalt['id'],
    'scout' => $scout['id'], 'props' => $props, 'version' => $v()]);
"""


# --------------------------------------------------------------------------------------------- phase 1: helpers
def run_helpers(smoke: Smoke) -> list[tuple[str, int, int, bool]]:
    rows: list[tuple[str, int, int, bool]] = []
    env = {k: v for k, v in os.environ.items() if not k.startswith("SHEETS_COMPANION_")}
    for name in HELPERS:
        print(f"[helper] {name}", flush=True)
        t0 = time.time()
        res = subprocess.run([sys.executable, str(HERE / name)], cwd=str(ROOT), env=env, capture_output=True, text=True, check=False)
        out = res.stdout + res.stderr
        m = re.search(r"(\d+) checks, (\d+) failed", out)
        if m:
            checks, failed = int(m.group(1)), int(m.group(2))
        else:  # verify_share prints one "ok"/"FAIL" line per check
            checks = len(re.findall(r"^\s+(?:ok|FAIL)\s", out, re.M))
            failed = len(re.findall(r"^\s+FAIL\s", out, re.M))
        ok = res.returncode == 0 and failed == 0 and checks > 0
        rows.append((name, checks, failed, ok))
        smoke.check(ok, f"helper {name} passed (exit {res.returncode}, {checks} checks, {failed} failed)")
        print(f"  {'PASS' if ok else 'FAIL'} — {checks} checks, {failed} failed, {time.time() - t0:.1f}s", flush=True)
        if not ok:
            print("\n".join("  | " + line for line in out.strip().splitlines()[-40:]))
    return rows


# --------------------------------------------------------------------------------------------- phase 2: matrix
def blankish(path: Path) -> bool:
    """True when the PNG is (nearly) one flat colour — a blank render."""
    try:
        from PIL import Image
    except ImportError:  # pragma: no cover - PIL ships with the system python here
        return path.stat().st_size < 4000
    with Image.open(path) as im:
        small = im.convert("L").resize((64, 64))
        lo, hi = small.getextrema()
        return hi - lo < 12


class Matrix:
    def __init__(self, smoke: Smoke, base: str) -> None:
        self.smoke = smoke
        self.base = base
        self.console: list[str] = []
        self.foreign: list[str] = []
        self.errors5xx: list[str] = []
        self.shots: list[str] = []

    def attach(self, page: Page) -> None:
        base = self.base
        page.on("console", lambda m: self.console.append(f"{page.url} {m.type}: {m.text}") if m.type == "error" else None)
        page.on("pageerror", lambda e: self.console.append(f"{page.url} pageerror: {e}"))
        page.on("request", lambda r: self.foreign.append(r.url) if not (r.url.startswith(base) or r.url.startswith("data:") or r.url.startswith("blob:")) else None)
        page.on("response", lambda r: self.errors5xx.append(f"{r.status} {r.url}") if r.status >= 500 else None)

    def new_context(self, browser, vp: dict) -> tuple[BrowserContext, Page]:
        ctx = browser.new_context(viewport=vp, accept_downloads=True)
        ctx.on("page", self.attach)
        ctx.on("response", lambda r: self.errors5xx.append(f"{r.status} {r.url}") if r.status >= 500 else None)
        return ctx, ctx.new_page()

    def clean(self, label: str) -> None:
        """Fail closed on any console error / page error / third-party request / 5xx since the last call."""
        self.smoke.check(self.console == [], f"{label}: console errors {self.console[:3]}")
        self.smoke.check(self.foreign == [], f"{label}: third-party requests {self.foreign[:3]}")
        self.smoke.check(self.errors5xx == [], f"{label}: HTTP 5xx {self.errors5xx[:3]}")
        self.console.clear()
        self.foreign.clear()
        self.errors5xx.clear()

    def surface(self, page: Page, label: str, skin: str | None, *, min_text: int = 20) -> None:
        if skin is not None:
            self.smoke.check(page.get_attribute("html", "data-skin-comp") == skin, f"{label}: data-skin-comp={page.get_attribute('html', 'data-skin-comp')}")
            want = "dark" if skin == "obsidian" else "light"
            self.smoke.check(page.get_attribute("html", "data-bs-theme") == want, f"{label}: data-bs-theme")
        text = page.evaluate("document.body ? document.body.innerText.trim().length : 0")
        self.smoke.check(text >= min_text, f"{label}: blank page ({text} chars)")
        self.smoke.overflow(page, label)

    def goto(self, page: Page, path: str, label: str, ready: str, skin: str | None) -> None:
        r = page.goto(self.base + path)
        self.smoke.check(r is not None and r.status == 200, f"{label}: HTTP {r.status if r else None}")
        page.wait_for_load_state("networkidle")
        page.wait_for_selector(ready, timeout=10000)
        self.surface(page, label, skin)

    def shot(self, page: Page, name: str, full: bool = True) -> None:
        page.screenshot(path=str(OUT / name), full_page=full)
        self.shots.append(name)


def overlay(page: Page, state: str) -> None:
    page.wait_for_function(f"document.body.dataset.sheetOverlay === '{state}'", timeout=5000)


def wait_saved(page: Page) -> None:
    page.wait_for_function("document.getElementById('sheet-save-state').dataset.state === 'saved'", timeout=10000)


def grid_ready(page: Page) -> None:
    page.wait_for_selector("#sheet-grid td.sheet-cell[data-active='1']", timeout=10000)


def open_search(page: Page, desktop: bool) -> None:
    if desktop:
        page.keyboard.press("Control+k")
    else:
        page.click("nav#sheet-bottom-bar [data-bb=search]")
    page.wait_for_selector("#cmdk-modal.show")
    overlay(page, "open")
    page.wait_for_function("document.activeElement && document.activeElement.id === 'cmdk-input'", timeout=5000)


def open_menu(page: Page) -> None:
    page.click("nav#sheet-bottom-bar [data-bb=menu]")
    page.wait_for_selector("#sheet-menu-sheet.show")
    overlay(page, "open")


def open_drawer(page: Page) -> None:
    page.click("#sheet-drawer-btn")
    page.wait_for_selector("#sheet-drawer.show")
    page.wait_for_function("!document.getElementById('sheet-drawer').classList.contains('showing')", timeout=5000)


def close_drawer(page: Page) -> None:
    page.click("#sheet-drawer .btn-close")
    page.wait_for_function("!document.getElementById('sheet-drawer').classList.contains('show')", timeout=5000)
    overlay(page, "closed")


def drawer_tabs(page: Page) -> list:
    return page.eval_on_selector_all("#sheet-drawer [role=tab]", "els => els.map(e => [e.dataset.tab, e.textContent.trim(), e.getAttribute('aria-disabled')])")


def api_json(page: Page, base: str, path: str) -> dict:
    return page.request.get(base + path).json()


def sign_in(m: Matrix, page: Page, skin: str, tag: str, shot: bool = True) -> None:
    m.goto(page, "/admin/login.php", f"login {skin} {tag}", "#username", skin)
    if shot:
        m.shot(page, f"login-{skin}-{tag}.png")
    page.fill("#username", ADMIN_USER)
    page.fill("#password", ADMIN_PASS)
    page.click("button[type=submit]")
    page.wait_for_load_state("networkidle")
    m.smoke.check(page.url.endswith("/admin/index.php"), f"login {skin} {tag}: lands on Home ({page.url})")


def sign_out(m: Matrix, page: Page, label: str, desktop: bool) -> None:
    if desktop:
        page.goto(m.base + "/admin/settings.php")
        page.click("form[action='/admin/logout.php'] button[type=submit] >> visible=true")
    else:
        page.goto(m.base + "/admin/index.php")
        open_menu(page)
        page.click("#sheet-menu-sheet [data-sign-out]")
    page.wait_for_load_state("networkidle")
    m.smoke.check("/admin/login.php" in page.url, f"sign out {label}: lands on login ({page.url})")
    page.goto(m.base + "/admin/index.php")
    m.smoke.check("/admin/login.php" in page.url, f"sign out {label}: Home now redirects to login")


def set_site_default(m: Matrix, page: Page, skin: str) -> None:
    page.goto(m.base + "/admin/settings.php?tab=appearance")
    page.select_option("#default_skin_slug", skin)
    page.click("#settings-site-default button[type=submit]")
    page.wait_for_load_state("networkidle")
    m.smoke.check(page.get_attribute("html", "data-skin-comp") == skin, f"site default skin → {skin}")


# --------------------------------------------------------------------------------------------- 2a: companion off
def walk_off(m: Matrix, page: Page, seed: dict, skin: str, tag: str) -> None:  # noqa: PLR0915
    s = m.smoke
    base = m.base
    desktop = tag == "desktop"
    L = f"{skin} {tag}"  # noqa: N806
    wb, cols = seed["workbook"], seed["cols"]
    wb_url = f"/admin/workbook.php?id={wb}"
    key = f"{skin}-{tag}"
    prop = seed["props"][key]
    slug = {c["id"]: c["slug"] for c in seed["columns"]}

    # ---- Home: workbook table, no Trash when nothing is trashed, no companion bubble
    m.goto(page, "/admin/index.php", f"home {L}", "section#sheet-home", skin)
    s.check(page.locator("h1").first.text_content().strip() == "Sheets", f"home {L}: h1 Sheets")
    s.check(page.locator("section#sheet-trash").count() == 0, f"home {L}: no #sheet-trash while nothing is trashed")
    s.check(page.locator("tr.sheet-wb-row:has-text('Q4 pipeline')").count() == 1, f"home {L}: Q4 pipeline listed")
    s.check(page.locator(".sheet-companion-bubble").count() == 0, f"home {L}: no companion bubble (off)")
    if desktop:
        nav = page.eval_on_selector_all(".sheet-nav-main [data-nav]", "els => els.map(e => e.innerText.replace(/\\s+/g, ' ').trim())")
        s.check(nav[:1] == ["Sheets"] and len(nav) == 3 and nav[2] == "Agents" and nav[1].startswith("Proposals"), f"home {L}: nav {nav}")
        s.check(page.locator("[data-new-workbook]").first.is_visible() and page.locator("[data-import-csv]").first.is_visible(), f"home {L}: + New workbook and Import CSV")
    else:
        bb = page.eval_on_selector_all("nav#sheet-bottom-bar [data-bb]", "els => els.map(e => e.dataset.bb)")
        s.check(bb == ["back", "search", "new", "menu"], f"home {L}: bottom bar {bb}")
    m.shot(page, f"home-{skin}-{tag}.png")
    m.clean(f"home {L}")

    # ---- Search: workbook title hit, then a row hit opens the workbook on that cell
    open_search(page, desktop)
    page.keyboard.type("pipeline")
    page.wait_for_selector("#cmdk-results [role=option]:has-text('Q4 pipeline')", timeout=10000)
    page.fill("#cmdk-input", "")
    page.keyboard.type("Cobalt")
    hit = f"#cmdk-results [data-row-id='{seed['cobalt']}']"
    page.wait_for_selector(hit, timeout=10000)
    s.check("Q4 pipeline / Deals" in page.inner_text("#cmdk-results"), f"search {L}: row hit shows workbook / table")
    s.overflow(page, f"search {L}")
    m.shot(page, f"search-{skin}-{tag}.png", full=False)
    with page.expect_navigation():
        page.click(hit)
    grid_ready(page)
    active = page.locator("#sheet-grid td.sheet-cell[data-active]").first.inner_text().strip()
    s.check(active == "Cobalt expansion", f"search {L}: row hit selects the matching cell ({active!r})")
    m.clean(f"search {L}")

    # ---- Always-editable grid
    m.goto(page, wb_url, f"grid {L}", "#sheet-grid td.sheet-cell[data-active='1']", skin)
    s.check(page.get_attribute("body", "data-sheet-mode") == "grid", f"grid {L}: data-sheet-mode=grid")
    s.check(page.locator(".sheet-companion-bubble").count() == 0, f"grid {L}: no bubble")
    if desktop:
        s.check(page.get_by_role("button", name=re.compile(r"^\s*Edit\s*$")).count() == 0, f"grid {L}: no Edit button")
    s.check(page.locator("#sheet-footer").is_visible(), f"grid {L}: footer visible")
    s.check(re.search(r"\d+ rows", page.inner_text("#sheet-rowcount")) is not None, f"grid {L}: footer row count ({page.inner_text('#sheet-rowcount')!r})")
    page.wait_for_selector(f"#sheet-footer .sheet-agg[data-column-id='{cols['amount']}'][data-agg=sum]", timeout=10000)
    formula = f"tr.sheet-row[data-row-id='{seed['cobalt']}'] td[data-column-id='{cols['weighted']}']"
    s.check(page.get_attribute(formula, "aria-readonly") == "true", f"grid {L}: formula cell aria-readonly")
    target = f"tr.sheet-row[data-row-id='{seed['cobalt']}'] td[data-column-id='{cols['amount']}']"
    value = str(4300 + SKINS.index(skin) * 10 + (0 if desktop else 1))
    if desktop:
        page.click(formula)
        page.keyboard.type("9")
        s.check(page.locator(".sheet-editor").count() == 0, f"grid {L}: typing on a formula cell opens no editor")
        page.keyboard.press("Escape")
        page.click(target)
        page.keyboard.type(value)
        s.check(page.locator(".sheet-editor__input").count() == 1, f"grid {L}: typing opens the inline editor")
        page.keyboard.press("Enter")
    else:
        page.click(target)
        page.click(target)  # second tap → the record card is the editor below 768px
        page.wait_for_selector(f"#sheet-drawer.show #card-f-{cols['amount']}", timeout=10000)
        s.check(page.evaluate("document.getElementById('sheet-drawer').classList.contains('offcanvas-bottom')"), f"grid {L}: card is a bottom sheet")
        page.fill(f"#card-f-{cols['amount']}", value)
        page.press(f"#card-f-{cols['amount']}", "Enter")
    wait_saved(page)
    s.check(page.inner_text("#sheet-save-state").strip() == "Saved", f"grid {L}: save state Saved")
    if not desktop:
        close_drawer(page)
    row = api_json(page, base, f"/api/get-row.php?id={seed['cobalt']}")["row"]
    s.check(row["cells"][str(cols["amount"])] == value, f"grid {L}: edit persisted ({row['cells'][str(cols['amount'])]} == {value})")
    m.shot(page, f"grid-{skin}-{tag}.png", full=False)
    m.clean(f"grid {L}")

    # ---- Personal Filter / Sort / Hide (never persisted to the workbook)
    v0 = api_json(page, base, f"/api/get-workbook.php?id={wb}")["workbook"]["version"]
    page.click("#sheet-filter-btn")
    page.wait_for_selector("#sheet-popover:not([hidden]) .sheet-filter-pop")
    page.check(f"#sheet-popover fieldset[data-slug='{slug[cols['stage']]}'] input[value='Won']")
    page.click("#sheet-popover .sheet-filter-pop button[type=submit]")
    page.wait_for_selector("#sheet-filter-chips .sheet-filter-chip", timeout=10000)
    s.check("Stage: Won" in page.inner_text("#sheet-filter-chips"), f"view {L}: filter chip")
    page.wait_for_function("/ of \\d+ rows/.test(document.getElementById('sheet-rowcount').innerText)", timeout=10000)
    page.click("#sheet-sort-btn")
    page.wait_for_selector("#sheet-popover:not([hidden]) #sheet-sort-col")
    page.select_option("#sheet-sort-col", slug[cols["amount"]])
    page.click("#sheet-popover label[for=sort-desc]")
    page.click("#sheet-popover .sheet-sort-pop button[type=submit]")
    page.wait_for_function(f"location.search.indexOf('sort=-{slug[cols['amount']]}') >= 0", timeout=10000)
    close_th = f"#sheet-grid th.sheet-col[data-column-id='{cols['close']}']"
    page.click(close_th + " .sheet-col__menu")
    page.wait_for_selector("#sheet-popover:not([hidden]) [data-item=hide]")
    page.click("#sheet-popover [data-item=hide]")
    page.wait_for_selector("#sheet-hidden-btn:not([hidden])", timeout=10000)
    s.check(page.inner_text("#sheet-hidden-btn").strip() == "1 hidden", f"view {L}: '1 hidden'")
    s.check(page.locator(close_th).count() == 0, f"view {L}: Close column hidden")
    qs = page.evaluate("location.search")
    s.check("f=" in qs and "sort=" in qs and "hide=" in qs, f"view {L}: view lives in the URL ({qs})")
    names = page.eval_on_selector_all(f"#sheet-grid tr.sheet-row td[data-column-id='{cols['name']}']", "els => els.map(e => e.innerText.trim())")
    s.check(names == ["Acme renewal", "Cobalt expansion"], f"view {L}: Won rows, Amount descending {names}")
    # Regression (P6-2): after a view change the name box / fx must follow the active cell's *displayed* address (§5.2),
    # not keep the previous view's address and value.
    addr = page.evaluate("""() => {
        const a = document.querySelector('#sheet-grid td.sheet-cell[data-active]');
        if (!a) { return null; }
        const cols = [...document.querySelectorAll('#sheet-grid thead th.sheet-col')].map(th => th.dataset.columnId);
        const rows = [...document.querySelectorAll('#sheet-grid tbody tr.sheet-row')];
        const ci = cols.indexOf(a.dataset.columnId), ri = rows.indexOf(a.closest('tr'));
        let n = ci + 1, L = '';
        while (n > 0) { const m = (n - 1) % 26; L = String.fromCharCode(65 + m) + L; n = Math.floor((n - 1) / 26); }
        return {want: L + (ri + 1), got: document.getElementById('sheet-namebox').value,
                cell: a.innerText.trim().replace(/[,\\s\\u00a0.]/g, ''), fx: (document.getElementById('sheet-fx') || {}).value || (document.getElementById('sheet-fx') || {}).textContent || ''};
    }""")
    s.check(addr is not None and addr["got"] == addr["want"], f"view {L}: name box follows the active cell after a view change {addr}")
    s.check(addr is not None and addr["fx"].replace(",", "").replace(".", "") == addr["cell"], f"view {L}: fx shows the active cell's value after a view change {addr}")
    stored = page.evaluate(f"Object.keys(localStorage).filter(k => k.indexOf('sheet.view.') === 0 && k.endsWith('.{seed['table']}'))")
    s.check(len(stored) == 1, f"view {L}: last view kept in localStorage {stored}")
    s.overflow(page, f"view {L}")
    m.shot(page, f"grid-view-{skin}-{tag}.png", full=False)
    v1 = api_json(page, base, f"/api/get-workbook.php?id={wb}")["workbook"]["version"]
    s.check(v1 == v0, f"view {L}: workbook version unchanged ({v0} → {v1})")
    csv = page.request.get(f"{base}/admin/export.php?wb={wb}&t={seed['table_slug']}")
    head = csv.body().decode("utf-8-sig").split("\r\n")[0]
    s.check("Close" in head and "Stage" in head, f"view {L}: Export CSV ignores personal hides ({head})")
    page.goto(base + wb_url)  # no query: the stored view comes back for this user only
    grid_ready(page)
    page.wait_for_selector("#sheet-filter-chips .sheet-filter-chip", timeout=10000)
    s.check(True, f"view {L}: view restored from localStorage")
    page.click("#sheet-filter-chips [data-action=clear-filter]")
    page.wait_for_function("!document.querySelector('#sheet-filter-chips .sheet-filter-chip')", timeout=10000)
    page.click("#sheet-hidden-btn")
    page.click("#sheet-popover [data-h=all]")
    page.wait_for_selector(close_th, timeout=10000)
    m.clean(f"view {L}")

    # ---- Drawer: exactly Row · History · Companion is off
    page.click(f"tr.sheet-row[data-row-id='{seed['cobalt']}'] td[data-column-id='{cols['name']}']")
    open_drawer(page)
    overlay(page, "open")
    tabs = drawer_tabs(page)
    s.check(tabs == [["row", "Row", None], ["history", "History", None], ["companion", "Companion is off", "true"]], f"drawer {L}: tabs {tabs}")
    s.check(page.locator("#sheet-drawer").count() == 1, f"drawer {L}: exactly one drawer")
    page.click("#sheet-drawer [data-tab=row]")
    page.wait_for_selector("#sheet-drawer #sheet-row-card")
    s.overflow(page, f"drawer row {L}")
    m.shot(page, f"drawer-row-{skin}-{tag}.png", full=False)
    page.click("#sheet-drawer [data-tab=history]")
    page.wait_for_selector("#sheet-drawer [data-history-list] a[data-version]", timeout=10000)
    s.check(page.locator("#sheet-drawer [data-history-list] a[data-version]").count() >= 2, f"drawer {L}: History lists revisions")
    s.overflow(page, f"drawer history {L}")
    m.shot(page, f"drawer-history-{skin}-{tag}.png", full=False)
    close_drawer(page)
    m.clean(f"drawer {L}")

    # ---- /admin/history.php compare
    m.goto(page, f"/admin/history.php?wb={wb}&a=1", f"history {L}", "table.sheet-history-table", skin)
    s.check(page.locator("table.sheet-diff").count() >= 1, f"history {L}: compare diff")
    s.check(page.locator("[data-restore-version]").count() >= 1, f"history {L}: Restore as v{{n+1}}")
    s.check(page.locator(".sheet-companion-bubble").count() == 0, f"history {L}: no bubble")
    m.shot(page, f"history-{skin}-{tag}.png")
    m.clean(f"history {L}")

    # ---- Export CSV (one click, a real download)
    m.goto(page, wb_url, f"export {L}", "#sheet-grid td.sheet-cell[data-active='1']", skin)
    with page.expect_download() as dl:
        if desktop:
            page.click(f".sheet-tab__menu[data-table-id='{seed['table']}']")
            page.click("#sheet-popover [data-item=export]")
        else:
            open_menu(page)
            page.click("#sheet-menu-sheet [data-menu-action=table-export]")
    d = dl.value
    data = Path(d.path()).read_bytes()
    s.check(d.suggested_filename == f"q4-pipeline-{seed['table_slug']}.csv", f"export {L}: filename {d.suggested_filename}")
    s.check(data.startswith(b"\xef\xbb\xbf") and b"\r\n" in data, f"export {L}: UTF-8 BOM + CRLF")
    s.check(data.decode("utf-8-sig").split("\r\n")[0] == "Name,Stage,Amount,Probability,Close,Weighted", f"export {L}: header row")
    if not desktop:
        page.keyboard.press("Escape")
    m.clean(f"export {L}")

    # ---- + New workbook → Untitled + Table 1 + Name + one empty row → rename → Trash → Restore → Delete forever
    page.goto(base + "/admin/index.php")
    with page.expect_navigation():
        page.click("[data-new-workbook] >> visible=true" if desktop else "nav#sheet-bottom-bar [data-bb=new]")
    page.wait_for_load_state("networkidle")
    grid_ready(page)
    m.surface(page, f"new-workbook {L}", skin)
    s.check(page.input_value("#sheet-title-input") == "Untitled workbook", f"new {L}: title Untitled workbook")
    s.check(page.evaluate("document.activeElement && document.activeElement.id === 'sheet-title-input'"), f"new {L}: title in inline-edit focus")
    tnames = page.eval_on_selector_all("#sheet-tabs .sheet-tab", "els => els.map(e => e.textContent.trim())") if desktop else \
        page.eval_on_selector_all("#sheet-table-select option", "els => els.filter(o => o.value !== 'new-table').map(o => o.textContent.trim())")
    s.check(tnames == ["Table 1"], f"new {L}: one table 'Table 1' {tnames}")
    heads = page.eval_on_selector_all("#sheet-grid th.sheet-col", "els => els.map(e => e.querySelector('.sheet-col__name').textContent.trim())")
    s.check(heads == ["Name"], f"new {L}: one column Name {heads}")
    s.check(page.locator("#sheet-grid tr.sheet-row").count() == 1, f"new {L}: one empty row")
    s.check(page.input_value("#sheet-namebox") == "A1" and page.locator("#sheet-grid td.sheet-cell[data-active='1']").inner_text().strip() == "", f"new {L}: A1 selected and empty")
    title = f"Smoke {skin} {tag}"
    page.fill("#sheet-title-input", title)
    page.keyboard.press("Enter")
    page.wait_for_function(f"document.getElementById('sheet-title').textContent.trim() === {json.dumps(title)}", timeout=10000)
    if desktop:
        page.wait_for_function("document.activeElement && document.activeElement.matches('td.sheet-cell[data-active]')", timeout=5000)
        page.keyboard.type("Hello")
        page.keyboard.press("Enter")
        wait_saved(page)
    m.shot(page, f"new-workbook-{skin}-{tag}.png", full=False)
    new_id = int(page.get_attribute("#sheet-workbook", "data-workbook-id"))
    page.click("#sheet-more-btn")
    with page.expect_navigation():
        page.click("[data-wb-action=trash]")
    page.wait_for_load_state("networkidle")
    s.check(page.url.endswith("/admin/index.php"), f"trash {L}: back on Home ({page.url})")
    m.surface(page, f"home-trash {L}", skin)
    trash_row = page.locator(f"section#sheet-trash tr.sheet-trash-row[data-workbook-id='{new_id}']")
    s.check(page.locator("section#sheet-trash").count() == 1 and trash_row.count() == 1, f"trash {L}: #sheet-trash lists the workbook")
    s.check(trash_row.locator("button", has_text="Restore").count() == 1 and trash_row.locator("button", has_text="Delete forever").count() == 1, f"trash {L}: Restore + Delete forever")
    s.check(page.locator("#sheet-toast .sheet-toast__undo").count() == 1, f"trash {L}: Undo toast")
    m.shot(page, f"home-trash-{skin}-{tag}.png")
    with page.expect_navigation():
        trash_row.locator("button", has_text="Restore").click()
    page.wait_for_load_state("networkidle")
    s.check(page.locator("section#sheet-trash").count() == 0 and page.locator(f"tr.sheet-wb-row[data-workbook-id='{new_id}']").count() == 1, f"trash {L}: Restore brings it back, Trash gone")
    page.goto(f"{base}/admin/workbook.php?id={new_id}")
    grid_ready(page)
    page.click("#sheet-more-btn")
    with page.expect_navigation():
        page.click("[data-wb-action=trash]")
    page.wait_for_load_state("networkidle")
    page.locator(f"section#sheet-trash tr.sheet-trash-row[data-workbook-id='{new_id}'] button", has_text="Delete forever").click()
    page.wait_for_selector("#sheet-confirm-modal.show")
    with page.expect_navigation():
        page.click("#sheet-confirm-go")
    page.wait_for_load_state("networkidle")
    s.check(page.locator("section#sheet-trash").count() == 0, f"trash {L}: Delete forever empties Trash (section absent)")
    s.check(page.locator(f"tr.sheet-wb-row[data-workbook-id='{new_id}']").count() == 0, f"trash {L}: deleted workbook gone")
    m.clean(f"new/trash {L}")

    # ---- Import CSV: one screen, one job
    m.goto(page, "/admin/import.php?mode=workbook", f"import {L}", "#sheet-import", skin)
    s.check(page.locator(".sheet-companion-bubble").count() == 0, f"import {L}: no bubble")
    page.set_input_files("#sheet-import-file", files=[{"name": f"vendors-{key}.csv", "mimeType": "text/csv", "buffer": IMPORT_CSV.encode()}])
    page.wait_for_selector("#sheet-import-preview:not([hidden])", timeout=10000)
    page.wait_for_function("!document.getElementById('sheet-import-submit').disabled", timeout=10000)
    btn = page.inner_text("#sheet-import-submit").strip()
    s.check(btn == "Import 3 rows", f"import {L}: primary '{btn}'")
    s.overflow(page, f"import mapper {L}")
    m.shot(page, f"import-{skin}-{tag}.png")
    with page.expect_navigation(timeout=15000):
        page.click("#sheet-import-submit")
    page.wait_for_load_state("networkidle")
    grid_ready(page)
    s.check("/admin/workbook.php" in page.url, f"import {L}: opens the new workbook ({page.url})")
    toast = page.locator("#sheet-toast .sheet-toast__msg")
    s.check(toast.count() == 1 and toast.inner_text().startswith("Imported 3 rows"), f"import {L}: toast ({toast.inner_text() if toast.count() else ''})")
    s.check(page.locator("#sheet-grid tr.sheet-row").count() == 3, f"import {L}: 3 rows imported")
    m.clean(f"import {L}")

    # ---- Proposals inbox → Edit & Accept on the record card
    m.goto(page, "/admin/proposals.php", f"proposals {L}", "article.sheet-proposal", skin)
    card = f"article.sheet-proposal[data-proposal-id='{prop['proposal']}']"
    s.check(page.locator(card).count() == 1, f"proposals {L}: this walk's card")
    acts = page.eval_on_selector_all(card + " [data-proposal-action]", "els => els.map(e => e.dataset.proposalAction)")
    s.check(acts == ["accept", "edit", "reject"], f"proposals {L}: actions {acts}")
    s.check(page.locator(".sheet-companion-bubble").count() == 0, f"proposals {L}: no bubble (off)")
    s.check(page.locator("input[type=checkbox][name*=select], [data-bulk]").count() == 0, f"proposals {L}: no bulk UI")
    m.shot(page, f"proposals-{skin}-{tag}.png")
    with page.expect_navigation():
        page.click(card + " [data-proposal-action=edit]")
    page.wait_for_selector("#sheet-drawer.show #sheet-row-card[data-review]", timeout=10000)
    s.check(page.input_value(f"#card-f-{cols['amount']}") == prop["amount"], f"edit-accept {L}: draft prefilled")
    s.check(page.inner_text("#sheet-row-card [data-card=save-accept]").strip() == "Save & Accept", f"edit-accept {L}: Save & Accept")
    s.check(page.locator("#sheet-review-banner").count() == 1, f"edit-accept {L}: review banner")
    s.overflow(page, f"edit-accept {L}")
    m.shot(page, f"edit-accept-{skin}-{tag}.png", full=False)
    mine = str(int(prop["amount"]) + 7)
    page.fill(f"#card-f-{cols['amount']}", mine)
    with page.expect_navigation(timeout=15000):
        page.click("#sheet-row-card [data-card=save-accept]")
    grid_ready(page)
    got = api_json(page, base, f"/api/get-proposal.php?id={prop['proposal']}")["proposal"]["status"]
    s.check(got == "accepted", f"edit-accept {L}: proposal accepted ({got})")
    cell_now = api_json(page, base, f"/api/get-row.php?id={prop['row']}")["row"]["cells"][str(cols["amount"])]
    s.check(cell_now == mine, f"edit-accept {L}: your edit saved ({cell_now})")
    m.clean(f"proposals {L}")

    # ---- Agents policies
    m.goto(page, "/admin/agents.php", f"agents {L}", "article.sheet-agent", skin)
    agent = f"article.sheet-agent[data-agent-id='{seed['scout']}']"
    labels = page.eval_on_selector_all(agent + " .sheet-policy__name", "els => els.map(e => e.textContent.trim())")
    s.check(labels == ["Read-only", "Propose", "Full control"], f"agents {L}: segments {labels}")
    s.check(page.eval_on_selector(agent + " input[name=level]:checked", "e => e.value") == "propose", f"agents {L}: Propose by default")
    s.check(page.locator(".sheet-companion-bubble").count() == 0, f"agents {L}: no bubble (off)")
    m.shot(page, f"agents-{skin}-{tag}.png")
    m.clean(f"agents {L}")

    # ---- Settings: Appearance · Share Links · Webhooks
    m.goto(page, "/admin/settings.php?tab=appearance", f"settings {L}", "#settings-appearance", skin)
    tabs = page.eval_on_selector_all(".sheet-settings-tabs .nav-link", "els => els.map(e => e.textContent.trim())")
    s.check(tabs == ["Appearance", "Share Links", "Webhooks"], f"settings {L}: tabs {tabs}")
    s.check(page.locator("[data-skin-card]").count() == 4, f"settings {L}: 4 skin cards")
    s.check(page.locator(".sheet-companion-bubble").count() == 0, f"settings {L}: no bubble (off)")
    m.shot(page, f"settings-{skin}-{tag}.png")
    m.goto(page, "/admin/settings.php?tab=share", f"settings share {L}", "#settings-share-accent", skin)
    s.check(page.get_attribute(".sheet-settings-tabs .nav-link[aria-current=page]", "href").endswith("tab=share"), f"settings {L}: Share Links current")
    m.shot(page, f"settings-share-{skin}-{tag}.png")
    m.goto(page, "/admin/settings.php?tab=webhooks", f"settings webhooks {L}", "#webhook-create", skin)
    m.shot(page, f"settings-webhooks-{skin}-{tag}.png")
    m.clean(f"settings {L}")

    # ---- Share: modal → Create link → public /share.php (skinless, every column) → Turn off
    m.goto(page, wb_url, f"share {L}", "#sheet-grid td.sheet-cell[data-active='1']", skin)
    page.click("#sheet-share-btn")
    page.wait_for_selector("#sheet-share-modal.show")
    overlay(page, "open")
    s.check(EVERY_COLUMN in page.inner_html("#sheet-share-modal [data-share-facts]"), f"share {L}: 'Everyone with the link sees every column.'")
    s.check(page.locator("#sheet-share-modal [data-share-off]").is_visible(), f"share {L}: no link yet → Create link")
    page.click("#sheet-share-create")
    page.wait_for_selector("#sheet-share-modal [data-share-on]:not([hidden])", timeout=10000)
    url = page.input_value("#sheet-share-url")
    s.check("/share.php?token=" in url, f"share {L}: share URL ({url})")
    s.overflow(page, f"share modal {L}")
    m.shot(page, f"share-modal-{skin}-{tag}.png", full=False)
    pub_ctx, pub = m.new_context(page.context.browser, VIEWPORTS[tag])
    try:
        r = pub.goto(url if url.startswith("http") else base + url)
        s.check(r is not None and r.status == 200, f"share public {L}: HTTP {r.status if r else None}")
        pub.wait_for_selector("h1.share-title")
        s.check(pub.get_attribute("html", "data-skin-comp") is None, f"share public {L}: no admin skin")
        s.check(pub.locator(".sheet-navbar, #sheet-bottom-bar, .sheet-companion-bubble, #cmdk-modal").count() == 0, f"share public {L}: no admin chrome")
        heads = pub.eval_on_selector_all("table.share-table thead th[data-share-type]", "els => els.map(e => e.innerText.trim())")
        s.check(heads == ["Name", "Stage", "Amount", "Probability", "Close", "Weighted"], f"share public {L}: every column {heads}")
        m.surface(pub, f"share public {L}", None)
        m.shot(pub, f"share-public-{skin}-{tag}.png")
    finally:
        pub_ctx.close()
    page.click("#sheet-share-off")
    page.click("#sheet-share-off-go")
    page.wait_for_selector("#sheet-share-modal [data-share-off]:not([hidden])", timeout=10000)
    gone = page.request.get(url if url.startswith("http") else base + url)
    s.check(gone.status == 404 and SHARE_404 in gone.text(), f"share {L}: turned-off link 404 ({gone.status})")
    page.keyboard.press("Escape")
    overlay(page, "closed")
    m.clean(f"share {L}")

    # ---- Companion off: /admin/companion.php 404s
    r = page.request.get(base + "/admin/companion.php")
    s.check(r.status == 404, f"companion off {L}: /admin/companion.php → {r.status}")

    sign_out(m, page, L, desktop)
    m.clean(f"sign out {L}")


# --------------------------------------------------------------------------------------------- 2b: companion on
def walk_on(m: Matrix, page: Page, seed: dict, skin: str, tag: str) -> None:
    s = m.smoke
    desktop = tag == "desktop"
    L = f"companion-on {skin} {tag}"  # noqa: N806
    bubble = "button.sheet-companion-bubble"

    m.goto(page, "/admin/index.php", f"home {L}", "section#sheet-home", skin)
    s.check(page.locator(bubble).count() == 1 and page.get_attribute(bubble, "aria-label") == f"Ask {COMPANION}", f"home {L}: bubble 'Ask {COMPANION}'")
    s.check(page.locator(bubble).is_visible(), f"home {L}: bubble visible")
    s.check("Ask Companion" not in page.content() and ">Companion<" not in page.content(), f"home {L}: no hard-coded default name")
    m.shot(page, f"companion-home-{skin}-{tag}.png", full=False)
    open_search(page, desktop)
    s.check(not page.locator(bubble).is_visible(), f"home {L}: bubble hidden while ⌘K is open")
    page.keyboard.press("Escape")
    overlay(page, "closed")
    page.click(bubble)
    page.wait_for_selector("#sheet-drawer.show")
    overlay(page, "open")
    s.check(page.get_attribute("#sheet-drawer", "data-drawer-tab") == "companion", f"home {L}: bubble opens the companion tab")
    page.wait_for_selector("#sheet-drawer [data-companion-mount] textarea", timeout=10000)
    tabs = drawer_tabs(page)
    s.check([t[:2] for t in tabs] == [["row", "Row"], ["history", "History"], ["companion", COMPANION]], f"home {L}: drawer tabs {tabs}")
    s.check(not page.locator(bubble).is_visible(), f"home {L}: bubble hidden while the drawer is open")
    s.overflow(page, f"home drawer {L}")
    m.shot(page, f"companion-drawer-{skin}-{tag}.png", full=False)
    close_drawer(page)
    m.clean(f"home {L}")

    for path, ready in (("/admin/proposals.php", "main#sheet-main"), ("/admin/agents.php", "article.sheet-agent"), ("/admin/settings.php", "#settings-appearance")):
        m.goto(page, path, f"{path} {L}", ready, skin)
        s.check(page.locator(bubble).count() == 1 and page.locator(bubble).is_visible(), f"{path} {L}: bubble present")
    for path, ready in ((f"/admin/workbook.php?id={seed['workbook']}", "#sheet-grid td.sheet-cell[data-active='1']"),
                        ("/admin/import.php?mode=workbook", "#sheet-import"), (f"/admin/history.php?wb={seed['workbook']}", "table.sheet-history-table")):
        m.goto(page, path, f"{path} {L}", ready, skin)
        s.check(page.locator(".sheet-companion-bubble").count() == 0, f"{path} {L}: no bubble")
    # still on history; go back to the grid: the companion is the drawer's third tab
    m.goto(page, f"/admin/workbook.php?id={seed['workbook']}", f"grid {L}", "#sheet-grid td.sheet-cell[data-active='1']", skin)
    s.check(page.get_attribute("body", "data-sheet-mode") == "grid", f"grid {L}: grid mode")
    open_drawer(page)
    page.click("#sheet-drawer [data-tab=companion]")
    page.wait_for_selector("#sheet-drawer [data-companion-mount] textarea", timeout=10000)
    s.check(drawer_tabs(page)[2][1] == COMPANION, f"grid {L}: third tab is {COMPANION}")
    s.overflow(page, f"grid drawer {L}")
    m.shot(page, f"companion-grid-{skin}-{tag}.png", full=False)
    close_drawer(page)
    m.clean(f"grid {L}")

    m.goto(page, "/admin/companion.php", f"companion page {L}", "[data-companion-mode=page] .companion-shell--page textarea", skin)
    s.check(page.title() == f"Ask {COMPANION} · Sheets", f"companion page {L}: title {page.title()!r}")
    s.check(page.locator(".sheet-companion-bubble, #sheet-bottom-bar").count() == 0, f"companion page {L}: no bubble, no bottom bar")
    w = page.eval_on_selector(".sheet-companion-page", "e => e.getBoundingClientRect().width")
    s.check(w <= 760.5, f"companion page {L}: column ≤ 760px ({w})")
    m.shot(page, f"companion-page-{skin}-{tag}.png", full=False)
    m.clean(f"companion page {L}")


# --------------------------------------------------------------------------------------------- pass runner
SELECT = {"skins": SKINS, "viewports": list(VIEWPORTS), "passes": ["off", "on"]}


def run_pass(smoke: Smoke, browser, name: str, extra_env: dict, walk) -> list[str]:
    tmp = Path(tempfile.mkdtemp(prefix=f"sheets-release-{name}-"))
    env = {k: v for k, v in os.environ.items() if not k.startswith("SHEETS_COMPANION_")}
    env.update(SHEETS_DB_PATH=str(tmp / "sheets.db"), SHEETS_COMPANION_DB_PATH=str(tmp / "companion_bridge.db"), **extra_env)
    server: subprocess.Popen | None = None
    shots: list[str] = []
    try:
        php([str(ROOT / "tools/bootstrap-admin.php"), f"--username={ADMIN_USER}", "--email=mark@example.invalid", f"--password={ADMIN_PASS}"], env)
        (tmp / "seed.php").write_text("<?php\n" + SEED_PHP)
        keys = [f"{skin}-{tag}" for skin in SKINS for tag in VIEWPORTS]
        seed = json.loads(php([str(tmp / "seed.php"), str(ROOT), json.dumps(keys)], env))

        port = free_port()
        base = f"http://127.0.0.1:{port}"
        server = subprocess.Popen(["php", "-S", f"127.0.0.1:{port}", "-t", str(PUBLIC)], env=env,
                                  stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        wait_for(base, server)
        m = Matrix(smoke, base)

        admin_ctx, admin = m.new_context(browser, VIEWPORTS["desktop"])
        try:
            sign_in(m, admin, "hey", f"{name}-admin", shot=False)
            for skin in SELECT["skins"]:
                print(f"[matrix:{name}] {skin}", flush=True)
                set_site_default(m, admin, skin)
                m.clean(f"{name} set default {skin}")
                for tag, vp in VIEWPORTS.items():
                    if tag not in SELECT["viewports"]:
                        continue
                    before = smoke.checks, len(smoke.failures)
                    ctx, page = m.new_context(browser, vp)
                    try:
                        sign_in(m, page, skin, tag, shot=(name == "off"))
                        walk(m, page, seed, skin, tag)
                    except Exception as e:  # noqa: BLE001 — record and keep going so one break shows all
                        lines = [ln.strip() for ln in str(e).splitlines() if ln.strip()]
                        where = next((ln for ln in lines if "waiting for" in ln), "")
                        smoke.check(False, f"{name} {skin} {tag}: aborted — {type(e).__name__}: {lines[0] if lines else ''} {where}")
                        try:
                            page.screenshot(path=str(OUT / f"error-{name}-{skin}-{tag}.png"), full_page=True)
                        except Exception:  # noqa: BLE001
                            pass
                    finally:
                        ctx.close()
                        m.clean(f"{name} {skin} {tag} (teardown)")
                    print(f"  {tag}: {smoke.checks - before[0]} checks, {len(smoke.failures) - before[1]} failed", flush=True)
            set_site_default(m, admin, "hey")
            m.clean(f"{name} reset default")
        finally:
            admin_ctx.close()
        shots = m.shots
    finally:
        if server is not None:
            server.kill()
            server.wait(timeout=5)
        shutil.rmtree(tmp, ignore_errors=True)
    return shots


def run_matrix(smoke: Smoke) -> list[str]:
    shots: list[str] = []
    with sync_playwright() as p:
        browser = p.chromium.launch(channel="chrome", headless=True)
        try:
            if "off" in SELECT["passes"]:
                shots += run_pass(smoke, browser, "off", {}, walk_off)
            if "on" in SELECT["passes"]:
                shots += run_pass(smoke, browser, "on", {
                "SHEETS_COMPANION_ENABLED": "1", "SHEETS_COMPANION_NAME": COMPANION,
                "SHEETS_COMPANION_POLL_KEY": "pk_" + secrets.token_hex(24),  # ephemeral, never written anywhere
            }, walk_on)
        finally:
            browser.close()

    for name in shots:
        path = OUT / name
        smoke.check(path.is_file() and not blankish(path), f"screenshot non-blank: {name}")
    surfaces = (OFF_SURFACES if "off" in SELECT["passes"] else ()) + (ON_SURFACES if "on" in SELECT["passes"] else ())
    expected = [f"{surf}-{skin}-{tag}.png" for skin in SELECT["skins"] for tag in SELECT["viewports"] for surf in surfaces]
    missing = [e for e in expected if e not in shots]
    smoke.check(missing == [], f"missing matrix screenshots ({len(missing)}): {missing[:6]}")
    return shots


def listeners() -> list[str]:
    res = subprocess.run(["pgrep", "-af", "^php -S"], capture_output=True, text=True, check=False)
    return [ln for ln in res.stdout.splitlines() if str(PUBLIC) in ln]


def main() -> int:
    ap = argparse.ArgumentParser(description=__doc__.split("\n")[0])
    ap.add_argument("--matrix-only", action="store_true", help="skip the five focused helper smokes")
    ap.add_argument("--helpers-only", action="store_true", help="run only the five focused helper smokes")
    ap.add_argument("--skins", default=",".join(SKINS), help="comma list (debugging; the release gate is all four)")
    ap.add_argument("--viewports", default=",".join(VIEWPORTS), help="comma list: desktop,mobile")
    ap.add_argument("--passes", default="off,on", help="comma list: off,on (companion off / on)")
    args = ap.parse_args()
    SELECT.update(skins=[x for x in args.skins.split(",") if x in SKINS], viewports=[x for x in args.viewports.split(",") if x in VIEWPORTS],
                  passes=[x for x in args.passes.split(",") if x in ("off", "on")])
    partial = SELECT != {"skins": SKINS, "viewports": list(VIEWPORTS), "passes": ["off", "on"]}
    OUT.mkdir(parents=True, exist_ok=True)
    t0 = time.time()
    leftover_before = listeners()

    helper_smoke = Smoke()
    rows: list[tuple[str, int, int, bool]] = []
    if not args.matrix_only:
        rows = run_helpers(helper_smoke)

    matrix = Smoke()
    shots: list[str] = []
    if not args.helpers_only:
        shots = run_matrix(matrix)

    leftover = [ln for ln in listeners() if ln not in leftover_before]
    matrix.check(leftover == [], f"php -S listeners left behind: {leftover}")

    print("\n================ Sanctum Sheets release smoke ================")
    for name, checks, failed, ok in rows:
        print(f"  helper  {name:<22} {checks:>5} checks  {failed:>3} failed  {'PASS' if ok else 'FAIL'}")
    helper_checks = sum(r[1] for r in rows)
    if not args.helpers_only:
        print(f"  matrix  4 skins × 2 viewports × companion off/on  {matrix.checks:>5} checks  {len(matrix.failures):>3} failed  "
              f"{'PASS' if not matrix.failures else 'FAIL'}")
        print(f"  screenshots: {len(shots)} matrix shots in {OUT}")
    failures = helper_smoke.failures + matrix.failures
    print(f"  total: {helper_checks + matrix.checks} checks ({helper_checks} helper + {matrix.checks} matrix), "
          f"{len(failures)} failed, {time.time() - t0:.0f}s")
    for f in failures[:40]:
        print("  FAIL", f)
    if partial:
        print(f"  PARTIAL run {SELECT} — not a release gate result")
    print("PASS" if not failures else "FAIL")
    print("(Visual review E is a human gate — not asserted by this script.)")
    return 1 if failures else 0


if __name__ == "__main__":
    sys.exit(main())
