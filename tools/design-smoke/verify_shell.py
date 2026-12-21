#!/usr/bin/env python3
"""Design smoke for the Sheets admin shell, Settings and the 4 Sanctum skins (P5-1) - VISUAL-SPEC §2-4, §12, §15, §16.

Run:  python3 tools/design-smoke/verify_shell.py
      (or /root/projects/sanctum-tasks/.venv/bin/python tools/design-smoke/verify_shell.py)

* Seeds a temp SQLite DB: bootstrap admin (tools/bootstrap-admin.php), live workbooks (one last updated by an
  agent, one with a very long title), one trashed workbook, one share link and one pending agent proposal.
* Starts `php -S 127.0.0.1:<ephemeral>` as a child of this script (docroot public/) and kills it in `finally`.
* Checks: login is not 5xx; sign-in works; nav labels are exactly `Sheets · Proposals 1 · Agents` + a Search ⌘K
  <button> + ⚙ Settings; html[data-skin-comp]/[data-bs-theme] for every skin via ?preview_skin= AND via a saved skin;
  body[data-sheet-overlay] open-count on #cmdk-modal and the mobile Menu sheet; no companion bubble; 0px horizontal
  overflow on login, Home and Settings x 4 skins x 2 viewports (390x844, 1280x800) with Menu / cmdk closed and open;
  only same-origin requests; no console errors; /share.php has no data-skin-comp and loads no skin CSS or fonts.
* Screenshots in build/design-smoke/: login.png, home-hey-desktop.png, home-hey-mobile.png,
  home-obsidian-desktop.png, settings-hey-desktop.png, settings-share-hey-desktop.png.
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
LABELS = {"hey": "HEY Bold", "ledger": "Ledger", "brutalist": "Brutalist", "obsidian": "Obsidian"}
DESKTOP = {"width": 1280, "height": 800}
MOBILE = {"width": 390, "height": 844}
VIEWPORTS = ((DESKTOP, "desktop"), (MOBILE, "mobile"))
ADMIN_USER = "mark"
ADMIN_PASS = "smoke-pass-123456"
SHOTS = ["login.png", "home-hey-desktop.png", "home-hey-mobile.png", "home-obsidian-desktop.png",
         "settings-hey-desktop.png", "settings-share-hey-desktop.png"]

SEED_PHP = r"""
require $argv[1] . '/public/includes/workbooks.php';
require_once $argv[1] . '/public/includes/sharing.php';
require_once $argv[1] . '/public/includes/proposals.php';
$db = sheetsGetDb();
$admin = sheetsGetUserById((int)$db->query("SELECT id FROM users WHERE username = 'mark'")->fetchColumn(), $db);
$agent = sheetsGetUserById(sheetsCreateUser(['username' => 'scout', 'display_name' => 'Scout', 'email' => 'scout@example.invalid', 'account_type' => 'agent'], $db)['id'], $db);
$pipe = sheetsCreateWorkbookForUi($admin['id'], 'Q3 Pipeline', $db);
sheetsUpdateRow($pipe['row']['id'], ['cells' => ['name' => 'Northwind'], 'expected_version' => 1], $agent['id'], $db);
sheetsCreateWorkbookForUi($admin['id'], 'Quarterly budget reconciliation across every regional office, with an intentionally very long title', $db);
sheetsCreateWorkbookForUi($admin['id'], 'Reading list', $db);
$old = sheetsCreateWorkbookForUi($admin['id'], 'Old plans', $db)['workbook'];
sheetsTrashWorkbook($old['id'], $admin['id'], null, $db);
$share = sheetsEnableShare($db, $admin, $pipe['workbook']['id']);
$row = sheetsRequireRow($pipe['row']['id'], $db);
sheetsSubmitProposal($agent, ['proposal_type' => 'cell_patch', 'workbook_id' => $pipe['workbook']['id'], 'table_id' => $pipe['table']['id'],
    'row_id' => $row['id'], 'base_version' => $row['version'], 'cells' => ['name' => 'Northwind Traders'], 'rationale' => 'Full company name'], $db);
echo json_encode(['token' => $share['share_token'], 'workbook' => $pipe['workbook']['id']]);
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


def open_cmdk(page: Page) -> None:
    page.click("#sheet-search-btn" if page.locator("#sheet-search-btn").is_visible() else "nav#sheet-bottom-bar [data-bb=search]")
    page.wait_for_selector("#cmdk-modal.show")
    overlay(page, "open")
    wait_cmdk_focus(page)


def wait_cmdk_focus(page: Page) -> None:
    page.wait_for_function("document.activeElement && document.activeElement.id === 'cmdk-input'", timeout=5000)


def close_overlay(page: Page) -> None:
    page.keyboard.press("Escape")
    overlay(page, "closed")
    page.wait_for_function("!document.querySelector('.modal-backdrop, .offcanvas-backdrop')")


def open_menu(page: Page) -> None:
    page.click("nav#sheet-bottom-bar [data-bb=menu]")
    page.wait_for_selector("#sheet-menu-sheet.show")
    overlay(page, "open")
    page.wait_for_function("document.getElementById('sheet-menu-sheet').contains(document.activeElement)", timeout=5000)


def sweep(page: Page, smoke: Smoke, base: str, skin: str, how: str, query: str) -> None:
    """Home + Settings tabs at both widths in one skin; overflow with Menu/cmdk closed and open."""
    theme = "dark" if skin == "obsidian" else "light"
    for vp, name in VIEWPORTS:
        page.set_viewport_size(vp)
        for path in ("/admin/index.php", "/admin/settings.php?tab=appearance", "/admin/settings.php?tab=share", "/admin/settings.php?tab=webhooks"):
            sep = "&" if "?" in path else "?"
            r = page.goto(f"{base}{path}{sep + query if query else ''}")
            label = f"{skin} ({how}) {name} {path}"
            smoke.check(r is not None and r.status == 200, f"{label} status {r.status if r else None}")
            smoke.check(page.get_attribute("html", "data-skin-comp") == skin, f"{label} data-skin-comp")
            smoke.check(page.get_attribute("html", "data-bs-theme") == theme, f"{label} data-bs-theme")
            fonts = page.eval_on_selector_all("link[href*='/assets/fonts/']", "ls => ls.map(l => l.getAttribute('href').split('?')[0])")
            smoke.check(fonts == [f"/assets/fonts/{skin}.css"], f"{label} loads only its own fonts {fonts}")
            smoke.overflow(page, label)
            if path != "/admin/index.php" and path != "/admin/settings.php?tab=appearance":
                continue
            open_cmdk(page)
            smoke.overflow(page, label + " cmdk open")
            close_overlay(page)
            if name == "mobile":
                open_menu(page)
                smoke.check(LABELS[skin] in page.inner_text("#sheet-menu-sheet"), f"{label} Menu names the skin")
                smoke.overflow(page, label + " Menu open")
                close_overlay(page)
            smoke.overflow(page, label + " overlays closed again")


def main() -> int:
    OUT.mkdir(parents=True, exist_ok=True)
    tmp = Path(tempfile.mkdtemp(prefix="sheets-shell-smoke-"))
    env = dict(os.environ, SHEETS_DB_PATH=str(tmp / "sheets.db"))
    server: subprocess.Popen | None = None
    smoke = Smoke()
    try:
        php([str(ROOT / "tools/bootstrap-admin.php"), f"--username={ADMIN_USER}", "--email=mark@example.invalid", f"--password={ADMIN_PASS}"], env)
        seed_file = tmp / "seed.php"
        seed_file.write_text("<?php\n" + SEED_PHP)
        seed = json.loads(php([str(seed_file), str(ROOT)], env))

        port = free_port()
        base = f"http://127.0.0.1:{port}"
        server = subprocess.Popen(["php", "-S", f"127.0.0.1:{port}", "-t", str(PUBLIC)], env=env,
                                  stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        wait_for(base, server)

        with sync_playwright() as p:
            browser = p.chromium.launch(channel="chrome", headless=True)
            ctx = browser.new_context(viewport=DESKTOP)
            page = ctx.new_page()
            anon = browser.new_context(viewport=DESKTOP).new_page()
            console: list[str] = []
            foreign: list[str] = []
            for pg in (page, anon):
                pg.on("console", lambda m: console.append(f"{m.type}: {m.text}") if m.type == "error" else None)
                pg.on("pageerror", lambda e: console.append(f"pageerror: {e}"))
                pg.on("request", lambda r: foreign.append(r.url) if not (r.url.startswith(base) or r.url.startswith("data:")) else None)

            # ---- login (signed out): not 5xx, site default skin, no overflow
            for vp, name in VIEWPORTS:
                anon.set_viewport_size(vp)
                r = anon.goto(base + "/admin/login.php")
                smoke.check(r is not None and r.status < 500, f"login {name} status {r.status if r else None}")
                smoke.check(anon.get_attribute("html", "data-skin-comp") == "hey", "login carries data-skin-comp=hey")
                smoke.check(anon.locator("nav#sheet-bottom-bar, .sheet-navbar__nav").count() == 0, "login has no app chrome")
                smoke.overflow(anon, f"login hey {name}")
            anon.set_viewport_size(DESKTOP)
            anon.goto(base + "/admin/login.php")
            anon.screenshot(path=str(OUT / "login.png"), full_page=True)

            page.goto(base + "/admin/index.php")
            smoke.check("/admin/login.php" in page.url, "unauthenticated /admin/index.php redirects to login")
            page.fill("#username", ADMIN_USER)
            page.fill("#password", "wrong-password")
            page.click("button[type=submit]")
            page.wait_for_load_state("networkidle")
            smoke.check("/admin/login.php" in page.url and page.locator(".alert-danger, .invalid-feedback, [role=alert]").count() > 0, "bad password stays on login with an error")
            # The failed sign-in is answered with HTTP 401 on purpose; Chrome logs that one response as a console error.
            expected_401 = [c for c in console if "status of 401" in c]
            smoke.check(len(expected_401) == 1, f"bad password answers 401 once ({expected_401})")
            console[:] = [c for c in console if c not in expected_401]
            page.fill("#username", ADMIN_USER)
            page.fill("#password", ADMIN_PASS)
            page.click("button[type=submit]")
            page.wait_for_load_state("networkidle")
            smoke.check(page.url.endswith("/admin/index.php"), f"sign-in lands on Home ({page.url})")

            # ---- chrome on Home (desktop)
            smoke.check(page.inner_text("h1").strip() == "Sheets", "Home h1 is Sheets")
            texts = page.eval_on_selector_all(".sheet-nav-main [data-nav]", "els => els.map(e => e.innerText.replace(/\\s+/g, ' ').trim())")
            smoke.check(texts == ["Sheets", "Proposals 1", "Agents"], f"nav labels {texts}")
            btn = page.locator(".sheet-navbar__nav > #sheet-search-btn")
            smoke.check(btn.count() == 1 and btn.evaluate("e => e.tagName") == "BUTTON", "Search is a <button> between the nav and Settings")
            smoke.check(btn.inner_text().replace("\n", " ").strip() == "Search ⌘K", "Search ⌘K label")
            end = page.eval_on_selector_all(".sheet-nav-end [data-nav]", "els => els.map(e => e.innerText.replace(/\\s+/g, ' ').trim())")
            smoke.check(end == ["⚙ Settings"], f"nav end {end}")
            smoke.check(page.locator("#cmdk-modal").count() == 1, "#cmdk-modal exists")
            smoke.check(page.locator("[class*=companion-bubble], #sheet-companion, [data-companion-bubble]").count() == 0, "no companion bubble")
            smoke.check(page.get_attribute("body", "data-sheet-mode") == "none", "Home data-sheet-mode=none")
            ctx_json = json.loads(page.get_attribute("main#sheet-main", "data-companion-context") or "{}")
            smoke.check(len(ctx_json) == 8 and ctx_json.get("page") == "sheets", f"context JSON has 8 keys {sorted(ctx_json)}")
            rows = page.eval_on_selector_all("#sheet-home tr.sheet-wb-row", "rs => rs.map(r => r.innerText)")
            smoke.check(len(rows) == 3, f"3 live workbooks on Home ({len(rows)})")
            smoke.check(page.locator("#sheet-home tr.sheet-wb-row .sheet-agent-chip, #sheet-home tr.sheet-wb-row [data-agent-chip]").count() >= 1, "agent chip on an agent-updated row")
            smoke.check(page.locator("section#sheet-trash").count() == 1, "#sheet-trash shown with a trashed workbook")
            smoke.check(page.locator(".sheet-nav-main .badge, .sheet-nav-main [data-proposals-badge]").first.is_visible(), "Proposals badge visible at 1")

            # overlay open-count with a real Bootstrap modal, by click and by ⌘K / Ctrl+K
            smoke.check(page.get_attribute("body", "data-sheet-overlay") == "closed", "overlay closed at rest")
            open_cmdk(page)
            page.wait_for_function("document.activeElement && document.activeElement.id === 'cmdk-input'", timeout=5000)
            page.keyboard.type("Pipeline")
            page.wait_for_selector("#cmdk-modal [role=option]:has-text('Q3 Pipeline')", timeout=5000)
            close_overlay(page)
            page.keyboard.press("Control+k")
            overlay(page, "open")
            wait_cmdk_focus(page)
            close_overlay(page)
            page.screenshot(path=str(OUT / "home-hey-desktop.png"), full_page=True)

            # ---- every skin via ?preview_skin= (admin preview, never saved)
            for skin in SKINS:
                sweep(page, smoke, base, skin, "preview", f"preview_skin={skin}")
                if skin == "obsidian":
                    page.set_viewport_size(DESKTOP)
                    page.goto(f"{base}/admin/index.php?preview_skin=obsidian")
                    page.screenshot(path=str(OUT / "home-obsidian-desktop.png"), full_page=True)
            page.set_viewport_size(DESKTOP)
            page.goto(base + "/admin/index.php")
            smoke.check(page.get_attribute("html", "data-skin-comp") == "hey", "preview_skin was not saved")

            # ---- every skin via a saved skin (Settings → Appearance); login follows the site default
            for skin in SKINS:
                page.set_viewport_size(DESKTOP)
                page.goto(base + "/admin/settings.php?tab=appearance")
                page.check(f"[data-skin-card={skin}] input[type=radio]")
                page.click("#settings-appearance button[type=submit]")
                page.wait_for_load_state("networkidle")
                smoke.check(page.get_attribute("html", "data-skin-comp") == skin, f"saved skin applies ({skin})")
                sweep(page, smoke, base, skin, "saved", "")
                page.set_viewport_size(DESKTOP)
                page.goto(base + "/admin/settings.php?tab=appearance")
                page.select_option("#default_skin_slug", skin)
                page.click("#settings-site-default button[type=submit]")
                page.wait_for_load_state("networkidle")
                for vp, name in VIEWPORTS:
                    anon.set_viewport_size(vp)
                    anon.goto(base + "/admin/login.php")
                    smoke.check(anon.get_attribute("html", "data-skin-comp") == skin, f"login follows the site default ({skin})")
                    smoke.overflow(anon, f"login {skin} {name}")
            page.set_viewport_size(DESKTOP)
            page.goto(base + "/admin/settings.php?tab=appearance")
            page.select_option("#default_skin_slug", "hey")
            page.click("#settings-site-default button[type=submit]")
            page.wait_for_load_state("networkidle")
            page.check("#skin-default")
            page.click("#settings-appearance button[type=submit]")
            page.wait_for_load_state("networkidle")
            smoke.check(page.get_attribute("html", "data-skin-comp") == "hey", "back to the site default (hey)")

            # ---- mobile chrome (hey): 48px header, bottom bar, Menu sheet with nav + skin + Sign out
            page.set_viewport_size(MOBILE)
            page.goto(base + "/admin/index.php")
            nav_h = page.evaluate("document.querySelector('.sheet-navbar').getBoundingClientRect().height")
            smoke.check(abs(nav_h - 48) <= 1, f"mobile header 48px (got {nav_h})")
            smoke.check(page.locator(".sheet-navbar__nav").is_hidden(), "mobile hides the top nav items")
            bb = page.eval_on_selector_all("nav#sheet-bottom-bar [data-bb]", "els => els.map(e => e.dataset.bb)")
            smoke.check(bb == ["back", "search", "new", "menu"], f"bottom bar items {bb}")
            smoke.check(page.get_attribute("nav#sheet-bottom-bar [data-bb=back]", "aria-disabled") == "true", "Back disabled on Home")
            page.screenshot(path=str(OUT / "home-hey-mobile.png"), full_page=False)
            open_menu(page)
            sheet = page.inner_text("#sheet-menu-sheet")
            menu = page.eval_on_selector_all("#sheet-menu-sheet [data-menu-nav]", "els => els.map(e => e.dataset.menuNav)")
            smoke.check(menu == ["sheets", "proposals", "agents", "settings"], f"Menu nav {menu}")
            smoke.check("HEY Bold" in sheet and "Sign out" in sheet, "Menu sheet has the skin name + Sign out")
            close_overlay(page)

            # ---- Settings screenshots (desktop, hey)
            page.set_viewport_size(DESKTOP)
            page.goto(base + "/admin/settings.php")
            tabs = page.eval_on_selector_all(".sheet-settings-tabs .nav-link", "els => els.map(e => e.textContent.trim())")
            smoke.check(tabs == ["Appearance", "Share Links", "Webhooks"], f"settings tabs {tabs}")
            smoke.check(page.locator("[data-skin-card]").count() == 4, "4 skin cards")
            page.screenshot(path=str(OUT / "settings-hey-desktop.png"), full_page=True)
            page.goto(base + "/admin/settings.php?tab=share")
            smoke.check(page.locator(f"tr[data-share-workbook-id='{seed['workbook']}']").count() == 1, "share link listed")
            page.fill("#share_accent", "#ffff00")
            page.click("form:has(#share_accent) button[type=submit]")
            page.wait_for_load_state("networkidle")
            smoke.check(page.locator("#share_accent_error").count() == 1 and page.get_attribute("#share_accent", "aria-invalid") == "true", "accent below 4.5:1 rejected inline")
            page.screenshot(path=str(OUT / "settings-share-hey-desktop.png"), full_page=True)

            # ---- share page stays skinless
            share_reqs: list[str] = []
            anon.on("request", lambda r: share_reqs.append(r.url))
            r = anon.goto(f"{base}/share.php?token={seed['token']}")
            smoke.check(r is not None and r.status == 200, "share page 200")
            smoke.check(anon.get_attribute("html", "data-skin-comp") is None, "/share.php has no data-skin-comp")
            smoke.check(not any("/assets/skins/" in u or "/assets/fonts/" in u or "/assets/css/sheets.css" in u for u in share_reqs), f"share loads no skin css/fonts: {share_reqs}")
            smoke.check(anon.locator("#sheet-bottom-bar, .sheet-navbar, #cmdk-modal").count() == 0, "share has no admin chrome")

            # ---- sign out
            page.goto(base + "/admin/settings.php")
            page.click("form[action='/admin/logout.php'] button[type=submit] >> visible=true")
            page.wait_for_load_state("networkidle")
            page.goto(base + "/admin/index.php")
            smoke.check("/admin/login.php" in page.url, "signed out")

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
