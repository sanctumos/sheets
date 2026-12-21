#!/usr/bin/env python3
"""Design smoke for the P5-2 workspace: the workbook grid, import screen, History - VISUAL-SPEC §3, §5, §7, §8, §10, §13.1, §15.

Run:  python3 tools/design-smoke/verify_workspace.py
      (or /root/projects/sanctum-tasks/.venv/bin/python tools/design-smoke/verify_workspace.py)

* Seeds a temp SQLite DB: bootstrap admin, workbook "Q4 pipeline" with a typed table (Text, Select, Number, Date,
  Checkbox + one formula column, one row whose formula errors), a second table, one pending agent proposal (banner),
  and two named revisions.
* Starts `php -S 127.0.0.1:<ephemeral>` as a child of this script (docroot public/) and kills it in `finally`.
* Checks: sign-in; nav labels exactly `Sheets · Proposals 1 · Agents`; no companion bubble; the drawer has exactly 3
  tabs (the third aria-disabled "Companion is off"); A1 active on load; editing a cell shows Saving… then Saved and the
  value persists; formula cells are read-only and the error cell shows ⚠; a paste over a formula column toasts
  "1 cell skipped — formula column"; the add-column hint is the exact line; the Share modal's locked sentences; ⌘K row
  hit jumps into the cell; History list + diff in the drawer; 0px horizontal overflow on workbook / import / history
  x 4 skins x 2 viewports (390x844, 1280x800), on the workbook with the drawer closed and open; only same-origin
  requests; no console errors; /share.php stays unskinned.
* Screenshots in build/design-smoke/: workbook-hey-desktop.png, workbook-hey-mobile.png, workbook-obsidian-desktop.png,
  workbook-drawer-hey-desktop.png, import-hey-desktop.png, history-hey-desktop.png.
"""
from __future__ import annotations

import json
import os
import shutil
import socket
import subprocess
import sys
import tempfile
import time
import urllib.request
from pathlib import Path

from playwright.sync_api import Page, sync_playwright

ROOT = Path(__file__).resolve().parents[2]
PUBLIC = ROOT / "public"
OUT = ROOT / "build" / "design-smoke"
SKINS = ["hey", "ledger", "brutalist", "obsidian"]
DESKTOP = {"width": 1280, "height": 800}
MOBILE = {"width": 390, "height": 844}
VIEWPORTS = ((DESKTOP, "desktop"), (MOBILE, "mobile"))
ADMIN_USER = "mark"
ADMIN_PASS = "smoke-pass-123456"
HINT = 'Math: = [Price] * [Qty]   ·   Join: = [First] & " " & [Last]   ·   Check: = IF([Spent] > [Budget], "Over", "OK")'
SHOTS = ["workbook-hey-desktop.png", "workbook-hey-mobile.png", "workbook-obsidian-desktop.png",
         "workbook-drawer-hey-desktop.png", "import-hey-desktop.png", "history-hey-desktop.png"]

SEED_PHP = r"""
require $argv[1] . '/public/includes/workbooks.php';
require_once $argv[1] . '/public/includes/sharing.php';
require_once $argv[1] . '/public/includes/proposals.php';
$db = sheetsGetDb();
$admin = sheetsGetUserById((int)$db->query("SELECT id FROM users WHERE username = 'mark'")->fetchColumn(), $db);
$agent = sheetsGetUserById(sheetsCreateUser(['username' => 'scout', 'display_name' => 'Scout', 'email' => 'scout@example.invalid', 'account_type' => 'agent'], $db)['id'], $db);
$made = sheetsCreateWorkbookForUi($admin['id'], 'Q4 pipeline', $db);
$wb = $made['workbook']['id'];
$t = $made['table']['id'];
$v = fn () => sheetsRequireWorkbook($wb, false, $db)['version'];
sheetsUpdateTable($t, ['name' => 'Deals', 'expected_version' => $v()], $admin['id'], $db);
$cols = ['name' => $made['column']['id']];
foreach ([['Stage', 'single_select', ['options' => [['label' => 'Won', 'slot' => 3], ['label' => 'Lost', 'slot' => 1], ['label' => 'Open', 'slot' => 5]]]],
          ['Amount', 'number', ['footer' => 'sum']], ['Probability', 'number', []], ['Close', 'date', []], ['Signed', 'checkbox', []]] as [$n, $ty, $x]) {
    $cols[strtolower($n)] = sheetsCreateColumn($t, ['name' => $n, 'col_type' => $ty, 'expected_version' => $v()] + $x, $admin['id'], $db)['column']['id'];
}
sheetsUpdateRow($made['row']['id'], ['cells' => ['name' => 'Acme renewal', 'stage' => 'Won', 'amount' => '12000', 'probability' => '1', 'close' => '2026-11-30', 'signed' => '1'], 'expected_version' => 1], $admin['id'], $db);
$birch = sheetsCreateRow($t, ['cells' => ['name' => 'Birch & Co', 'stage' => 'Lost', 'amount' => '3400', 'probability' => '0', 'close' => '2026-12-02']], $admin['id'], $db);
$cobalt = sheetsCreateRow($t, ['cells' => ['name' => 'Cobalt expansion', 'stage' => 'Open', 'amount' => '4200', 'probability' => '0.5', 'close' => '2026-12-18']], $admin['id'], $db);
$ghost = sheetsCreateRow($t, ['cells' => ['name' => 'Ghost deal', 'stage' => 'Open', 'amount' => '900', 'probability' => '0']], $admin['id'], $db);
for ($i = 1; $i <= 12; $i++) {
    sheetsCreateRow($t, ['cells' => ['name' => "Lead $i", 'stage' => 'Open', 'amount' => (string)(1000 + $i * 250), 'probability' => '0.25']], $admin['id'], $db);
}
// Formula: Per point = Amount / Probability; Ghost deal (probability 0) shows ⚠ Division by zero.
$cols['weighted'] = sheetsCreateColumn($t, ['name' => 'Per point', 'col_type' => 'number', 'formula' => '= [Amount] / [Probability]', 'expected_version' => $v()], $admin['id'], $db)['column']['id'];
sheetsSnapshotWorkbook($wb, ['change_summary' => 'Kickoff numbers'], $admin['id'], $db);
$notes = sheetsCreateTable($wb, ['name' => 'Contacts', 'expected_version' => $v()], $admin['id'], $db)['table'];
sheetsCreateColumn($notes['id'], ['name' => 'Person', 'expected_version' => $v()], $admin['id'], $db);
sheetsCreateRow($notes['id'], ['cells' => ['person' => 'Priya']], $admin['id'], $db);
sheetsSnapshotWorkbook($wb, ['change_summary' => 'Added contacts'], $admin['id'], $db);
$row = sheetsRequireRow($birch['id'], $db);
sheetsSubmitProposal($agent, ['proposal_type' => 'cell_patch', 'workbook_id' => $wb, 'table_id' => $t,
    'row_id' => $row['id'], 'base_version' => $row['version'], 'cells' => ['stage' => 'Won'], 'rationale' => 'Signed yesterday'], $db);
$share = sheetsEnableShare($db, $admin, $wb);
echo json_encode(['workbook' => $wb, 'table' => $t, 'cols' => $cols, 'cobalt' => $cobalt['id'], 'ghost' => $ghost['id'], 'token' => $share['share_token']]);
"""


def free_port() -> int:
    with socket.socket(socket.AF_INET, socket.SOCK_STREAM) as s:
        s.bind(("127.0.0.1", 0))
        return int(s.getsockname()[1])


def php(args: list[str], env: dict) -> str:
    res = subprocess.run(["php", *args], text=True, capture_output=True, env=env, check=False)
    if res.returncode != 0:
        raise RuntimeError(f"php {args[0]} failed: {res.stderr}\n{res.stdout}")
    return res.stdout


def wait_for(base: str, proc: subprocess.Popen) -> None:
    deadline = time.time() + 10
    last = ""
    while time.time() < deadline:
        if proc.poll() is not None:
            raise RuntimeError("php -S exited early")
        try:
            with urllib.request.urlopen(base + "/api/health.php", timeout=2) as r:
                if json.loads(r.read().decode()).get("app") == "sanctum-sheets":
                    return
        except Exception as e:  # noqa: BLE001
            last = str(e)
        time.sleep(0.1)
    raise RuntimeError("server did not start: " + last)


class Smoke:
    def __init__(self) -> None:
        self.failures: list[str] = []
        self.checks = 0

    def check(self, ok: bool, label: str) -> None:
        self.checks += 1
        if not ok:
            self.failures.append(label)
            print("  FAIL", label)

    def overflow(self, page: Page, label: str) -> None:
        sw = page.evaluate("Math.max(document.documentElement.scrollWidth, document.body.scrollWidth)")
        iw = page.evaluate("document.documentElement.clientWidth")
        self.check(sw <= iw, f"{label}: horizontal overflow {sw - iw}px (scrollWidth {sw} > {iw})")


def overlay(page: Page, state: str) -> None:
    page.wait_for_function(f"document.body.dataset.sheetOverlay === '{state}'", timeout=5000)


def cell(page: Page, row_id: int, col_id: int) -> str:
    return f"tr.sheet-row[data-row-id='{row_id}'] td[data-column-id='{col_id}']"


def wait_saved(page: Page) -> None:
    page.wait_for_function("document.getElementById('sheet-save-state').dataset.state === 'saved'", timeout=8000)


def open_drawer(page: Page) -> None:
    page.click("#sheet-drawer-btn")
    page.wait_for_selector("#sheet-drawer.show")
    page.wait_for_function("!document.getElementById('sheet-drawer').classList.contains('showing')", timeout=5000)


def close_drawer(page: Page) -> None:
    page.click("#sheet-drawer .btn-close")
    page.wait_for_function("!document.getElementById('sheet-drawer').classList.contains('show')", timeout=5000)


def main() -> int:
    OUT.mkdir(parents=True, exist_ok=True)
    tmp = Path(tempfile.mkdtemp(prefix="sheets-workspace-smoke-"))
    env = dict(os.environ, SHEETS_DB_PATH=str(tmp / "sheets.db"))
    server: subprocess.Popen | None = None
    smoke = Smoke()
    try:
        php([str(ROOT / "tools/bootstrap-admin.php"), f"--username={ADMIN_USER}", "--email=mark@example.invalid", f"--password={ADMIN_PASS}"], env)
        seed_file = tmp / "seed.php"
        seed_file.write_text("<?php\n" + SEED_PHP)
        seed = json.loads(php([str(seed_file), str(ROOT)], env))
        wb, cols = seed["workbook"], seed["cols"]
        wb_url = f"/admin/workbook.php?id={wb}"

        port = free_port()
        base = f"http://127.0.0.1:{port}"
        server = subprocess.Popen(["php", "-S", f"127.0.0.1:{port}", "-t", str(PUBLIC)], env=env,
                                  stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        wait_for(base, server)

        with sync_playwright() as p:
            browser = p.chromium.launch(channel="chrome", headless=True)
            ctx = browser.new_context(viewport=DESKTOP)
            ctx.grant_permissions(["clipboard-read", "clipboard-write"], origin=base)
            page = ctx.new_page()
            console: list[str] = []
            foreign: list[str] = []
            page.on("console", lambda m: console.append(f"{m.type}: {m.text}") if m.type == "error" else None)
            page.on("pageerror", lambda e: console.append(f"pageerror: {e}"))
            page.on("request", lambda r: foreign.append(r.url) if not (r.url.startswith(base) or r.url.startswith("data:")) else None)

            # ---- sign in, open the workbook
            page.goto(base + "/admin/login.php")
            page.fill("#username", ADMIN_USER)
            page.fill("#password", ADMIN_PASS)
            page.click("button[type=submit]")
            page.wait_for_load_state("networkidle")
            r = page.goto(base + wb_url)
            smoke.check(r is not None and r.status == 200, "workbook page 200")
            page.wait_for_selector("#sheet-grid td.sheet-cell[data-active='1']")
            texts = page.eval_on_selector_all(".sheet-nav-main [data-nav]", "els => els.map(e => e.innerText.replace(/\\s+/g, ' ').trim())")
            smoke.check(texts == ["Sheets", "Proposals 1", "Agents"], f"nav labels {texts}")
            smoke.check(page.locator("[class*=companion-bubble], #sheet-companion, [data-companion-bubble]").count() == 0, "no companion bubble")
            smoke.check(page.get_attribute("body", "data-sheet-mode") == "grid", "workbook is grid mode")
            smoke.check("t=table-1" in page.url, f"URL rewritten with the table slug ({page.url})")
            smoke.check(page.locator("#sheet-proposals-banner").inner_text().strip() == "1 proposal for this workbook → Review", "proposals banner")
            tabs = page.eval_on_selector_all("#sheet-drawer [role=tab]", "els => els.map(e => [e.dataset.tab, e.textContent.trim(), e.getAttribute('aria-disabled')])")
            smoke.check(tabs == [["row", "Row", None], ["history", "History", None], ["companion", "Companion is off", "true"]], f"drawer tabs {tabs}")
            smoke.check(page.locator("#sheet-drawer").count() == 1, "exactly one #sheet-drawer")
            smoke.check(page.input_value("#sheet-namebox") == "A1", "A1 on load")
            smoke.check(page.locator("#sheet-grid td.sheet-cell[data-active='1']").get_attribute("data-column-id") == str(cols["name"]), "A1 is the first column")
            smoke.check(page.evaluate("document.activeElement && document.activeElement.matches('td.sheet-cell[data-active]')"), "the grid has focus on A1")

            # ---- read-only formula cells and the ⚠ error cell
            err = page.locator(cell(page, seed["ghost"], cols["weighted"]))
            smoke.check(err.get_attribute("aria-readonly") == "true" and err.get_attribute("data-error") == "1", "formula error cell: aria-readonly + data-error")
            smoke.check("⚠" in err.inner_text() and (err.get_attribute("title") or "") != "", "error cell shows ⚠ with a title, never blank")
            page.click(cell(page, seed["ghost"], cols["weighted"]))
            smoke.check("Division by zero" in page.inner_text(".sheet-fx-output"), "fx bar shows the error message")
            smoke.check(page.locator(".sheet-fx-edit").is_visible(), "Edit formula link on a formula cell")
            page.keyboard.type("9")
            smoke.check(page.locator(".sheet-editor").count() == 0, "typing on a formula cell opens no editor")

            # ---- edit a cell: Saving… → Saved; the value persists across a reload
            target = cell(page, seed["cobalt"], cols["amount"])
            page.click(target)
            page.keyboard.type("4300")
            smoke.check(page.locator(".sheet-editor__input").count() == 1, "typing opens the inline editor")
            page.keyboard.press("Enter")
            wait_saved(page)
            smoke.check(page.inner_text("#sheet-save-state").strip() == "Saved", "save state reads Saved")
            smoke.check(page.locator(target).inner_text().strip() in ("4,300", "4.300", "4 300"), f"grouped display ({page.locator(target).inner_text()})")
            smoke.check(page.input_value("#sheet-namebox") != "", "selection moved down after Enter")
            smoke.check(not page.locator("#sheet-undo").is_disabled(), "undo enabled after an edit")
            # invalid input never leaves the editor
            page.click(target)
            page.keyboard.type("lots")
            page.keyboard.press("Enter")
            smoke.check(page.locator(".sheet-editor__input").count() == 1, "invalid number stays in the editor")
            page.keyboard.press("Escape")
            page.reload()
            page.wait_for_selector("#sheet-grid td.sheet-cell[data-active='1']")
            smoke.check(page.locator(target).inner_text().strip() in ("4,300", "4.300", "4 300"), "edit persisted")

            # ---- paste over a formula column: skipped with the locked toast
            page.click(cell(page, seed["cobalt"], cols["signed"]))
            page.evaluate("""() => {
                const dt = new DataTransfer();
                dt.setData('text/plain', 'TRUE\\t777');
                document.activeElement.dispatchEvent(new ClipboardEvent('paste', {clipboardData: dt, bubbles: true, cancelable: true}));
            }""")
            page.wait_for_selector("#sheet-toast .sheet-toast__msg", timeout=8000)
            toast = page.inner_text("#sheet-toast .sheet-toast__msg")
            smoke.check(toast == "Pasted 1 cell · 1 cell skipped — formula column", f"paste toast ({toast})")
            wait_saved(page)

            # ---- add-column popover: the exact one-line hint
            page.click("#sheet-col-add-btn")
            page.wait_for_selector("#sheet-popover:not([hidden]) #sheet-newcol-name")
            smoke.check(page.input_value("#sheet-newcol-name") == "Column 8", f"default name ({page.input_value('#sheet-newcol-name')})")
            page.click("#sheet-col-formula summary")
            smoke.check(page.inner_text("#sheet-formula-hint") == HINT, "formula hint is the exact line")
            smoke.check(page.locator("#newcol_type-single_select").is_disabled(), "Select disabled for a formula result")
            page.keyboard.press("Escape")

            # ---- Share modal: the locked sentences, in order
            page.click("#sheet-share-btn")
            page.wait_for_selector("#sheet-share-modal.show")
            page.wait_for_function("document.getElementById('sheet-share-modal').contains(document.activeElement)", timeout=5000)
            facts = page.eval_on_selector_all("#sheet-share-modal [data-share-facts] li", "els => els.map(e => e.innerText.trim())")
            smoke.check(facts == ["Anyone with the link sees the current version of every table.",
                                  "Everyone with the link sees every column. Hiding a column only hides it for you.",
                                  "Proposals and history are never shared."], f"share sentences {facts}")
            smoke.check(page.inner_text("#sheet-share-modal [data-share-facts] li:nth-child(2) strong") == "every column", "'every column' is bold")
            smoke.check(page.input_value("#sheet-share-url").startswith(base + "/share.php") or "/share.php" in page.input_value("#sheet-share-url"), "existing link shown")
            page.keyboard.press("Escape")
            overlay(page, "closed")

            # ---- ⌘K row hit jumps into the cell (This workbook scope)
            page.click(cell(page, seed["cobalt"], cols["name"]))
            page.keyboard.press("Control+k")
            overlay(page, "open")
            page.wait_for_selector("#cmdk-scope [aria-pressed=true]:has-text('This workbook')")
            page.keyboard.type("Priya")
            page.wait_for_selector("#cmdk-results [data-row-id]", timeout=8000)
            smoke.check("Q4 pipeline / Contacts" in page.inner_text("#cmdk-results [data-row-id]"), "row hit shows {workbook} / {table}")
            with page.expect_navigation():
                page.click("#cmdk-results [data-row-id]")
            page.wait_for_function("document.querySelector('#sheet-grid td.sheet-cell[data-active]') && document.querySelector('#sheet-grid td.sheet-cell[data-active]').innerText.trim() === 'Priya'", timeout=8000)
            smoke.check("t=contacts" in page.url or "Contacts" in page.inner_text("#sheet-tabs .sheet-tab[aria-selected=true]"), "⌘K row hit opened the other table on the matching cell")
            page.goto(base + wb_url)
            page.wait_for_selector("#sheet-grid td.sheet-cell[data-active='1']")

            # ---- drawer: Row card + History list and diff
            page.click(cell(page, seed["cobalt"], cols["name"]))
            page.keyboard.press("Shift+Enter")
            page.wait_for_selector("#sheet-drawer.show #sheet-row-card")
            overlay(page, "open")
            smoke.check(page.inner_text("#sheet-row-card .sheet-row-card__name") == "Cobalt expansion", "record card names the row")
            smoke.check(page.locator("#sheet-row-card .sheet-row-card__field").count() == 7, "record card lists every column")
            page.click("#sheet-drawer [data-tab=history]")
            page.wait_for_selector("#sheet-drawer [data-history-list] a[data-version]", timeout=8000)
            n = page.locator("#sheet-drawer [data-history-list] a[data-version]").count()
            smoke.check(n >= 2, f"History lists the revisions ({n})")
            page.locator("#sheet-drawer [data-history-list] a[data-version]").last.click()
            page.wait_for_selector("#sheet-drawer [data-history-diff] .sheet-history-diff", timeout=8000)
            smoke.check(page.locator("#sheet-drawer [data-restore-version]").count() == 1, "Restore as v{n+1} in the drawer")
            smoke.check(page.locator("#sheet-drawer [data-full-diff]").count() == 1, "⤢ Full diff link")
            page.screenshot(path=str(OUT / "workbook-drawer-hey-desktop.png"), full_page=False)
            close_drawer(page)
            overlay(page, "closed")
            page.screenshot(path=str(OUT / "workbook-hey-desktop.png"), full_page=False)

            # ---- geometry: workbook / import / history x 4 skins x 2 viewports, drawer closed and open
            routes = [(wb_url, "workbook"), ("/admin/import.php?mode=workbook", "import"), (f"/admin/history.php?wb={wb}", "history")]
            for skin in SKINS:
                theme = "dark" if skin == "obsidian" else "light"
                for vp, vname in VIEWPORTS:
                    page.set_viewport_size(vp)
                    for path, pname in routes:
                        sep = "&" if "?" in path else "?"
                        r = page.goto(f"{base}{path}{sep}preview_skin={skin}")
                        label = f"{pname} {skin} {vname}"
                        smoke.check(r is not None and r.status == 200, f"{label} status {r.status if r else None}")
                        smoke.check(page.get_attribute("html", "data-skin-comp") == skin and page.get_attribute("html", "data-bs-theme") == theme, f"{label} skin")
                        if pname == "workbook":
                            page.wait_for_selector("#sheet-grid td.sheet-cell[data-active='1']")
                        smoke.overflow(page, label)
                        if pname == "workbook":
                            open_drawer(page)
                            smoke.overflow(page, label + " drawer open")
                            if vname == "mobile":
                                smoke.check(page.evaluate("document.getElementById('sheet-drawer').classList.contains('offcanvas-bottom')"), f"{label} drawer is a bottom sheet")
                            close_drawer(page)
                            smoke.overflow(page, label + " drawer closed again")
                            if skin == "hey" and vname == "mobile":
                                bb = page.eval_on_selector_all("nav#sheet-bottom-bar [data-bb]", "els => els.map(e => e.innerText.replace(/\\s+/g, ' ').trim())")
                                smoke.check(bb == ["‹ Back", "⌕ Search", "＋ Row", "☰ Menu"] or [b.split(" ")[-1] for b in bb] == ["Back", "Search", "Row", "Menu"], f"mobile bottom bar {bb}")
                                page.screenshot(path=str(OUT / "workbook-hey-mobile.png"), full_page=False)
                            if skin == "obsidian" and vname == "desktop":
                                page.screenshot(path=str(OUT / "workbook-obsidian-desktop.png"), full_page=False)
                        if skin == "hey" and vname == "desktop" and pname == "import":
                            page.screenshot(path=str(OUT / "import-hey-desktop.png"), full_page=True)
                        if skin == "hey" and vname == "desktop" and pname == "history":
                            page.screenshot(path=str(OUT / "history-hey-desktop.png"), full_page=True)
            page.set_viewport_size(DESKTOP)

            # ---- /share.php stays skinless
            anon = browser.new_context(viewport=DESKTOP).new_page()
            share_reqs: list[str] = []
            anon.on("request", lambda r: share_reqs.append(r.url))
            anon.on("console", lambda m: console.append(f"share {m.type}: {m.text}") if m.type == "error" else None)
            r = anon.goto(f"{base}/share.php?token={seed['token']}")
            smoke.check(r is not None and r.status == 200, "share page 200")
            smoke.check(anon.get_attribute("html", "data-skin-comp") is None, "/share.php has no data-skin-comp")
            smoke.check(not any("/assets/skins/" in u or "/assets/fonts/" in u or "/assets/css/sheets.css" in u or "/assets/js/grid" in u for u in share_reqs), f"share loads no skin/grid assets: {share_reqs}")
            smoke.check(all(u.startswith(base) or u.startswith("data:") for u in share_reqs), "share requests are same-origin")

            smoke.check(foreign == [], f"third-party requests: {foreign[:5]}")
            smoke.check(console == [], f"console errors: {console[:5]}")
            browser.close()
    finally:
        if server is not None:
            server.kill()
            server.wait(timeout=5)
        shutil.rmtree(tmp, ignore_errors=True)

    missing = [s for s in SHOTS if not (OUT / s).is_file()]
    smoke.check(missing == [], f"missing screenshots {missing}")
    print(f"\n{smoke.checks} checks, {len(smoke.failures)} failed")
    for s in SHOTS:
        print("  screenshot:", OUT / s)
    if smoke.failures:
        print("FAIL")
        return 1
    print("PASS")
    return 0


if __name__ == "__main__":
    sys.exit(main())
