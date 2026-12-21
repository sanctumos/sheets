#!/usr/bin/env python3
"""Design smoke for the P5-4 companion (flagged) - VISUAL-SPEC §2.2, §2.3, §3, §10, §14, §16.7, §17.

Run:  SHEETS_COMPANION_ENABLED=1 python3 tools/design-smoke/verify_companion.py
      (or /root/projects/sanctum-tasks/.venv/bin/python tools/design-smoke/verify_companion.py)

* Starts `php -S 127.0.0.1:<ephemeral>` as a child of this script (docroot public/) with SHEETS_COMPANION_ENABLED=1,
  a NON-default SHEETS_COMPANION_NAME (Zephyr), a random SHEETS_COMPANION_POLL_KEY and a temp
  SHEETS_COMPANION_DB_PATH; later restarts it with the flag at the shipped default (unset). Every server is killed in
  `finally`, so no `php -S` is left behind.
* Seeds a temp SQLite DB: bootstrap admin, an agent account (the companion's own, policy `propose`) with a standard
  API key, and a workbook whose first cell is a secret string.
* Checks: bubble `button.sheet-companion-bubble[aria-label="Ask Zephyr"]` (the name is not hard-coded), 56px, fixed,
  HEY stamp; it opens the one 3-tab drawer on the companion tab with the chat mounted, clears data-attention, and hides
  while the overlay is open; `/` opens it on Home but not while the grid has focus; on the workbook page the companion
  is the drawer's third tab (no bubble); Send posts a context with exactly the eight §2.3 keys and no cell content;
  this script acts as the companion: polls /companion-bridge/api/v1/poll.php with the poll key (context ids only, no
  cell content), acks, files a proposal under its own agent key and replies with metadata.proposal_id -> the UI shows
  `± Cells sent to Proposals → Review` linking to /admin/proposals.php; an unseen reply sets the attention dot;
  `⤢ Expand` carries the eight keys to /admin/companion.php, a centered ≤ 760px column with no bubble and no bottom
  bar; no key plaintext in the DOM; same-origin requests only; no console errors; 0px horizontal overflow on Home and
  companion.php x 4 skins x 2 viewports; reduced motion disables the bubble transition; with the flag at the shipped
  default, /admin/companion.php 404s and Home has no bubble.
* Screenshots in build/design-smoke/: companion-hey-desktop.png, companion-hey-mobile.png,
  companion-page-hey-desktop.png, companion-obsidian-desktop.png.
"""
from __future__ import annotations

import json
import os
import secrets
import shutil
import socket
import subprocess
import tempfile
import time
import urllib.parse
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
NAME = "Zephyr"
SECRET = "SECRET-CELL-7f3a91"
CHIP = "± Cells sent to Proposals → Review"
KEYS = ["page", "workbook_id", "workbook_version", "table_id", "row_id", "column_id", "filter_active", "focused_proposal_id"]
SHOTS = ["companion-hey-desktop.png", "companion-hey-mobile.png", "companion-page-hey-desktop.png", "companion-obsidian-desktop.png"]

SEED_PHP = r"""
require $argv[1] . '/public/includes/workbooks.php';
require_once $argv[1] . '/public/includes/tables.php';
$db = sheetsGetDb();
$admin = sheetsGetUserById((int)$db->query("SELECT id FROM users WHERE username = 'mark'")->fetchColumn(), $db);
$bot = sheetsCreateUser(['username' => 'helper', 'display_name' => 'Helper', 'email' => 'helper@example.invalid', 'account_type' => 'agent'], $db);
$made = sheetsCreateWorkbookForUi($admin['id'], 'Ops budget', $db);
sheetsUpdateRow($made['row']['id'], ['cells' => [$made['column']['id'] => $argv[2]], 'expected_version' => 1], $admin['id'], $db);
$key = sheetsCreateApiKey($bot['id'], 'companion agent', [], 'standard', $db);
echo json_encode(['workbook' => $made['workbook']['id'], 'table' => $made['table']['id'], 'row' => $made['row']['id'],
    'column' => $made['column']['id'], 'agent_key' => $key['api_key']]);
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


def start_server(env: dict) -> tuple[subprocess.Popen, str]:
    port = free_port()
    base = f"http://127.0.0.1:{port}"
    proc = subprocess.Popen(["php", "-S", f"127.0.0.1:{port}", "-t", str(PUBLIC)], env=env,
                            stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    wait_for(base, proc)
    return proc, base


def stop(proc: subprocess.Popen | None) -> None:
    if proc is not None and proc.poll() is None:
        proc.kill()
        proc.wait(timeout=5)


def bridge(base: str, method: str, ep: str, token: str, body: dict | None = None, query: dict | None = None) -> tuple[int, dict]:
    """The companion agent's side: plain HTTP to the bridge with the poll key (never through the browser)."""
    url = f"{base}/companion-bridge/api/v1/{ep}.php" + ("?" + urllib.parse.urlencode(query) if query else "")
    data = json.dumps(body).encode() if body is not None else None
    req = urllib.request.Request(url, data=data, method=method, headers={"Authorization": "Bearer " + token, "Content-Type": "application/json", "Accept": "application/json"})
    try:
        with urllib.request.urlopen(req, timeout=10) as r:
            return r.status, json.loads(r.read().decode())
    except urllib.error.HTTPError as e:
        return e.code, json.loads(e.read().decode() or "{}")


def api(base: str, method: str, path: str, key: str, body: dict | None = None) -> tuple[int, dict]:
    data = json.dumps(body).encode() if body is not None else None
    req = urllib.request.Request(base + path, data=data, method=method, headers={"X-API-Key": key, "Content-Type": "application/json", "Accept": "application/json"})
    try:
        with urllib.request.urlopen(req, timeout=10) as r:
            return r.status, json.loads(r.read().decode())
    except urllib.error.HTTPError as e:
        return e.code, json.loads(e.read().decode() or "{}")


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


def login(page: Page, base: str) -> None:
    page.goto(base + "/admin/login.php")
    page.fill("#username", ADMIN_USER)
    page.fill("#password", ADMIN_PASS)
    page.click("button[type=submit]")
    page.wait_for_load_state("networkidle")


def drawer_open(page: Page) -> None:
    page.wait_for_selector("#sheet-drawer.show")
    page.wait_for_function("!document.getElementById('sheet-drawer').classList.contains('showing')", timeout=5000)


def close_drawer(page: Page) -> None:
    page.click("#sheet-drawer .btn-close")
    page.wait_for_function("!document.getElementById('sheet-drawer').classList.contains('show') && document.body.dataset.sheetOverlay === 'closed'", timeout=5000)


def tabs(page: Page) -> list:
    return page.eval_on_selector_all("#sheet-drawer [role=tab]", "els => els.map(e => [e.dataset.tab, e.textContent.trim(), e.getAttribute('aria-disabled'), e.getAttribute('aria-selected')])")


def poll_until(base: str, key: str, pred, timeout: float = 10) -> dict | None:
    deadline = time.time() + timeout
    while time.time() < deadline:
        s, b = bridge(base, "GET", "poll", key, query={"since_id": 0, "limit": 50})
        if s == 200:
            for m in b["data"]["messages"]:
                if pred(m):
                    return m
        time.sleep(0.3)
    return None


def main() -> int:
    OUT.mkdir(parents=True, exist_ok=True)
    for s in SHOTS:
        (OUT / s).unlink(missing_ok=True)
    tmp = Path(tempfile.mkdtemp(prefix="sheets-companion-smoke-"))
    poll_key = "pk_" + secrets.token_hex(24)
    base_env = {k: v for k, v in os.environ.items() if not k.startswith("SHEETS_COMPANION_")}
    base_env.update(SHEETS_DB_PATH=str(tmp / "sheets.db"), SHEETS_COMPANION_DB_PATH=str(tmp / "companion_bridge.db"))
    on_env = dict(base_env, SHEETS_COMPANION_ENABLED="1", SHEETS_COMPANION_NAME=NAME, SHEETS_COMPANION_POLL_KEY=poll_key)
    server: subprocess.Popen | None = None
    smoke = Smoke()
    try:
        php([str(ROOT / "tools/bootstrap-admin.php"), f"--username={ADMIN_USER}", "--email=mark@example.invalid", f"--password={ADMIN_PASS}"], base_env)
        seed_file = tmp / "seed.php"
        seed_file.write_text("<?php\n" + SEED_PHP)
        seed = json.loads(php([str(seed_file), str(ROOT), SECRET], base_env))
        wb = seed["workbook"]

        server, base = start_server(on_env)
        s, h = bridge(base, "GET", "health", "x")
        smoke.check(s == 200 and h.get("enabled") is True, f"bridge health enabled ({s} {h})")

        with sync_playwright() as p:
            browser = p.chromium.launch(channel="chrome", headless=True)
            ctx = browser.new_context(viewport=DESKTOP)
            page = ctx.new_page()
            console: list[str] = []
            foreign: list[str] = []
            posted: list[dict] = []
            page.on("console", lambda m: console.append(f"{m.type}: {m.text}") if m.type == "error" else None)
            page.on("pageerror", lambda e: console.append(f"pageerror: {e}"))
            page.on("request", lambda r: foreign.append(r.url) if not (r.url.startswith(base) or r.url.startswith("data:")) else None)

            def on_req(r) -> None:
                if r.method == "POST" and "/companion-bridge/api/v1/messages.php" in r.url:
                    try:
                        posted.append(json.loads(r.post_data or "{}"))
                    except ValueError:
                        posted.append({"raw": r.post_data})
            page.on("request", on_req)
            login(page, base)

            # ---- Home: the bubble, labelled from config
            r = page.goto(base + "/admin/index.php")
            smoke.check(r is not None and r.status == 200, "home 200")
            bubble = page.locator("button.sheet-companion-bubble")
            smoke.check(bubble.count() == 1, "exactly one bubble button on Home")
            smoke.check(bubble.get_attribute("aria-label") == f"Ask {NAME}", f"bubble labelled Ask {NAME} ({bubble.get_attribute('aria-label')})")
            smoke.check("Ask Companion" not in page.content(), "no default name in markup")
            box = bubble.bounding_box()
            smoke.check(box is not None and round(box["width"]) == 56 and round(box["height"]) == 56, f"bubble 56px ({box})")
            smoke.check(box is not None and abs((DESKTOP["width"] - box["x"] - box["width"]) - 24) <= 1 and abs((DESKTOP["height"] - box["y"] - box["height"]) - 24) <= 1, f"bubble at right/bottom 24px ({box})")
            st = page.evaluate("(() => { const s = getComputedStyle(document.querySelector('.sheet-companion-bubble')); return [s.position, s.borderTopWidth, s.boxShadow, s.animationName]; })()")
            smoke.check(st[0] == "fixed", f"bubble fixed ({st[0]})")
            smoke.check(st[1] == "2px" and st[2] not in ("none", ""), f"HEY stamp on the bubble button ({st[1]}, {st[2]})")
            smoke.check(st[3] == "none", "no bubble animation")
            smoke.check(page.locator("#sheet-drawer").count() == 1, "exactly one #sheet-drawer on Home")
            t = tabs(page)
            smoke.check([x[:3] for x in t] == [["row", "Row", "true"], ["history", "History", "true"], ["companion", NAME, None]], f"3 tabs, Row/History disabled, third = name ({t})")
            smoke.check(page.locator("script[type=module][src^='/assets/js/companion.js']").count() == 1, "companion.js module loaded")

            # Bubble → drawer on the companion tab, chat mounted, bubble hidden while open (overlay).
            bubble.click()
            drawer_open(page)
            smoke.check(page.get_attribute("#sheet-drawer", "data-drawer-tab") == "companion", "drawer opens on the companion tab")
            smoke.check(page.get_attribute("#sheet-drawer [data-tab=companion]", "aria-selected") == "true", "companion tab selected")
            page.wait_for_selector("#sheet-drawer [data-companion-mount] .companion-shell--drawer .companion-composer textarea")
            smoke.check(page.get_attribute("body", "data-sheet-overlay") == "open", "overlay open")
            smoke.check(not bubble.is_visible(), "bubble hidden while the drawer is open (CSS)")
            smoke.check(page.locator("#sheet-drawer .companion-brand").inner_text().strip() == NAME, "chat header shows the configured name")
            close_drawer(page)
            smoke.check(bubble.is_visible(), "bubble back after close")

            # `/` opens the companion outside the grid and inputs; ignored while typing.
            page.focus("body")
            page.keyboard.press("/")
            drawer_open(page)
            smoke.check(page.get_attribute("#sheet-drawer", "data-drawer-tab") == "companion", "`/` opens the companion on Home")
            close_drawer(page)
            page.click("#sheet-search-btn")
            page.wait_for_selector("#cmdk-modal.show")
            page.wait_for_function("document.activeElement && document.activeElement.id === 'cmdk-input'")
            page.keyboard.type("/x")
            smoke.check(page.input_value("#cmdk-input") == "/x", "`/` types into inputs")
            page.keyboard.press("Escape")
            page.wait_for_function("document.body.dataset.sheetOverlay === 'closed'")

            # ---- workbook page: no bubble; companion = third drawer tab; no `/` while the grid has focus
            page.goto(f"{base}/admin/workbook.php?id={wb}")
            page.wait_for_selector("#sheet-grid td.sheet-cell")
            smoke.check(page.locator(".sheet-companion-bubble").count() == 0, "no bubble on the workbook page")
            smoke.check(page.get_attribute("body", "data-sheet-mode") == "grid", "grid mode")
            ctx_attr = page.get_attribute("#sheet-main", "data-companion-context") or ""
            smoke.check(SECRET not in ctx_attr and list(json.loads(ctx_attr).keys()) == KEYS, "workbook context: eight keys, no cell content")
            page.click(f"tr.sheet-row[data-row-id='{seed['row']}'] td.sheet-cell[data-column-id='{seed['column']}']")
            smoke.check(page.evaluate("!!document.activeElement.closest('#sheet-grid-scroll, #sheet-grid')"), "grid has focus")
            page.keyboard.press("/")
            page.wait_for_timeout(400)
            smoke.check(not page.locator("#sheet-drawer.show").count(), "`/` does not open the companion while the grid has focus")
            page.keyboard.press("Escape")
            page.wait_for_timeout(200)
            page.click("#sheet-drawer-btn")
            drawer_open(page)
            page.click("#sheet-drawer [data-tab=companion]")
            t = tabs(page)
            smoke.check([x[:3] for x in t] == [["row", "Row", None], ["history", "History", None], ["companion", NAME, None]], f"workbook drawer: 3 tabs, third = {NAME} ({t})")
            page.wait_for_selector("#sheet-drawer [data-companion-mount] textarea")
            exp = page.locator("#sheet-drawer [data-companion-expand]")
            smoke.check(exp.count() == 1 and "Expand" in exp.inner_text(), "⤢ Expand in the drawer")
            exp.hover()
            href = exp.get_attribute("href") or ""
            smoke.check(href.startswith("/admin/companion.php?ctx="), f"Expand href ({href[:60]})")
            ectx = json.loads(urllib.parse.unquote(href.split("ctx=", 1)[1])) if "ctx=" in href else {}
            smoke.check(list(ectx.keys()) == KEYS and ectx.get("workbook_id") == wb and SECRET not in href, f"Expand context: eight keys ({list(ectx.keys())})")

            # Send → the posted context is exactly the eight keys, and no cell content.
            page.fill("#sheet-drawer [data-companion-mount] textarea", "Can you total the budget?")
            page.click("#sheet-drawer .companion-composer button[type=submit]")
            page.wait_for_selector("#sheet-drawer .companion-msg--user")
            smoke.check(len(posted) == 1, f"one message posted ({len(posted)})")
            sent = posted[0] if posted else {}
            smoke.check(sorted(sent.keys()) in (["body", "context"], ["body", "context", "thread_id"]), f"post body keys {sorted(sent.keys())}")
            smoke.check(list((sent.get("context") or {}).keys()) == KEYS, f"posted context has exactly the eight keys ({list((sent.get('context') or {}).keys())})")
            smoke.check(SECRET not in json.dumps(sent), "the secret cell never leaves the browser in the context")
            smoke.check((sent.get("context") or {}).get("workbook_id") == wb, "context carries the workbook id")
            smoke.check(page.locator("#sheet-drawer .companion-msg-chip").first.inner_text().strip() == "▦ Ops budget", "workbook chip on the user message")

            # ---- this script is the companion: poll (poll key) → ack → proposal under its own agent key → reply
            s, b = bridge(base, "GET", "poll", "wrong-key")
            smoke.check(s == 401, f"poll with a wrong key is refused ({s})")
            m = poll_until(base, poll_key, lambda x: x["body"] == "Can you total the budget?")
            smoke.check(m is not None, "poll returns the message")
            user_token = ""
            if m is not None:
                user_token = m["api_key"]
                smoke.check(list(m["context"].keys()) == KEYS, f"polled context: eight keys ({list(m['context'].keys())})")
                smoke.check(SECRET not in json.dumps(m), "polled message carries no cell content")
                smoke.check(m["context"]["workbook_id"] == wb and m["context"]["row_id"] == seed["row"], "polled context ids")
                s, b = bridge(base, "POST", "ack", poll_key, {"ids": [m["message_id"]]})
                smoke.check(s == 200 and b["data"]["acked"] == 1, f"ack ({s})")
                s, pb = api(base, "POST", "/api/create-proposal.php", seed["agent_key"], {
                    "proposal_type": "cell_patch", "workbook_id": wb, "table_id": seed["table"], "row_id": seed["row"],
                    "base_version": 2, "cells": {str(seed["column"]): "Total: 42"}, "rationale": "Asked in chat."})
                smoke.check(s == 201, f"the companion files a proposal under its own agent account ({s} {pb.get('error')})")
                pid = pb.get("data", {}).get("proposal", {}).get("id")
                s, b = bridge(base, "POST", "reply", poll_key, {"thread_id": m["thread_id"], "in_reply_to_id": m["message_id"], "body": "I sent a change for review.", "metadata": {"proposal_id": pid}})
                smoke.check(s == 201, f"reply posted ({s})")
            chip = page.locator("#sheet-drawer a.companion-msg-chip")
            chip.wait_for(timeout=15000)
            smoke.check(chip.inner_text().strip() == CHIP, f"proposal chip text ({chip.inner_text().strip()})")
            smoke.check(chip.get_attribute("href") == "/admin/proposals.php", "chip links to /admin/proposals.php")
            smoke.check(page.locator("#sheet-drawer .companion-msg--assistant").count() >= 1, "reply rendered")
            smoke.check(user_token != "" and user_token not in page.content(), "no hidden key in the workbook DOM")
            close_drawer(page)

            # ---- unseen reply → attention dot on the Home bubble; opening clears it
            page.goto(base + "/admin/index.php")
            page.click("button.sheet-companion-bubble")
            drawer_open(page)
            page.wait_for_selector("#sheet-drawer .companion-msg--assistant")
            page.fill("#sheet-drawer [data-companion-mount] textarea", "ping")
            page.click("#sheet-drawer .companion-composer button[type=submit]")
            page.wait_for_function("document.querySelectorAll('#sheet-drawer .companion-msg--user').length >= 2")
            smoke.check(list((posted[-1].get("context") or {}).keys()) == KEYS and posted[-1]["context"]["page"] == "sheets", "Home context: eight keys, page=sheets")
            close_drawer(page)
            m2 = poll_until(base, poll_key, lambda x: x["body"] == "ping")
            smoke.check(m2 is not None, "second message polled")
            if m2 is not None:
                bridge(base, "POST", "reply", poll_key, {"thread_id": m2["thread_id"], "in_reply_to_id": m2["message_id"], "body": "pong"})
            try:
                page.wait_for_selector("button.sheet-companion-bubble[data-attention='1']", timeout=15000)
                ok = True
            except Exception:  # noqa: BLE001
                ok = False
            smoke.check(ok, "unseen reply sets data-attention=1")
            dot = page.evaluate("getComputedStyle(document.querySelector('.sheet-companion-bubble'), '::after').backgroundColor")
            danger = page.evaluate("(() => { const d = document.createElement('i'); d.style.color = 'var(--sheet-danger)'; document.body.appendChild(d); const c = getComputedStyle(d).color; d.remove(); return c; })()")
            smoke.check(dot == danger, f"attention dot is --sheet-danger ({dot} vs {danger})")
            page.click("button.sheet-companion-bubble")
            drawer_open(page)
            smoke.check(page.get_attribute("button.sheet-companion-bubble", "data-attention") == "0", "opening clears the attention dot")
            page.wait_for_function("[...document.querySelectorAll('#sheet-drawer .companion-msg--assistant')].some(e => e.textContent.includes('pong'))")
            smoke.overflow(page, "home drawer open 1280")
            page.screenshot(path=str(OUT / "companion-hey-desktop.png"), full_page=False)
            close_drawer(page)

            # ---- the four bubble pages; never on import/history/companion
            for path in ("/admin/proposals.php", "/admin/agents.php", "/admin/settings.php"):
                page.goto(base + path)
                smoke.check(page.locator("button.sheet-companion-bubble").count() == 1, f"bubble on {path}")
                smoke.check(page.locator("#sheet-drawer").count() == 1, f"one drawer on {path}")
            for path in (f"/admin/import.php?mode=workbook", f"/admin/history.php?wb={wb}"):
                page.goto(base + path)
                smoke.check(page.locator(".sheet-companion-bubble").count() == 0, f"no bubble on {path}")

            # ---- companion.php: centered ≤ 760px column, no bubble, no bottom bar, same skin + nav
            page.goto(base + "/admin/index.php")
            page.click("button.sheet-companion-bubble")
            drawer_open(page)
            page.wait_for_selector("#sheet-drawer [data-companion-expand]")
            page.click("#sheet-drawer [data-companion-expand]")
            page.wait_for_url("**/admin/companion.php?ctx=*")
            smoke.check(page.title() == f"Ask {NAME} · Sheets", f"page title ({page.title()})")
            smoke.check(list(json.loads(page.get_attribute("#sheet-main", "data-companion-context")).keys()) == KEYS, "companion page context: eight keys")
            smoke.check(json.loads(page.get_attribute("#sheet-main", "data-companion-context"))["page"] == "companion", "page=companion")
            page.wait_for_selector("[data-companion-mode=page] .companion-shell--page textarea")
            smoke.check(page.locator(".sheet-companion-bubble").count() == 0, "no bubble on companion.php")
            smoke.check(page.locator("#sheet-bottom-bar").count() == 0, "no bottom bar on companion.php")
            smoke.check(page.locator("nav.sheet-navbar").is_visible(), "same nav")
            col = page.locator(".sheet-companion-page").bounding_box()
            smoke.check(col is not None and col["width"] <= 760.5, f"column ≤ 760px ({col})")
            if col is not None:
                left, right = col["x"], DESKTOP["width"] - col["x"] - col["width"]
                smoke.check(abs(left - right) <= 20, f"column centered ({left:.0f} / {right:.0f})")
            page.wait_for_selector("[data-companion-mode=page] a.companion-msg-chip")
            smoke.check(user_token not in page.content() and poll_key not in page.content(), "no key plaintext in the companion page DOM")
            page.screenshot(path=str(OUT / "companion-page-hey-desktop.png"), full_page=False)
            page.set_viewport_size(MOBILE)
            smoke.check(page.locator("#sheet-bottom-bar").count() == 0, "no bottom bar on companion.php at 390px")
            smoke.overflow(page, "companion page 390")
            page.goto(base + "/admin/index.php")
            smoke.check(page.locator("button.sheet-companion-bubble").is_visible(), "bubble visible at 390px")
            mb = page.locator("button.sheet-companion-bubble").bounding_box()
            bar = page.locator("#sheet-bottom-bar").bounding_box()
            smoke.check(mb is not None and bar is not None and mb["y"] + mb["height"] <= bar["y"] and abs(MOBILE["width"] - mb["x"] - mb["width"] - 16) <= 1, f"mobile bubble 16px right, above the bottom bar ({mb}, {bar})")
            page.screenshot(path=str(OUT / "companion-hey-mobile.png"), full_page=False)
            page.set_viewport_size(DESKTOP)

            # ---- geometry: Home (bubble visible) + companion.php x 4 skins x 2 viewports
            for skin in SKINS:
                theme = "dark" if skin == "obsidian" else "light"
                for vp, vname in VIEWPORTS:
                    page.set_viewport_size(vp)
                    for path, pname in (("/admin/index.php", "home"), ("/admin/companion.php", "companion")):
                        r = page.goto(f"{base}{path}?preview_skin={skin}")
                        label = f"{pname} {skin} {vname}"
                        smoke.check(r is not None and r.status == 200, f"{label} status")
                        smoke.check(page.get_attribute("html", "data-skin-comp") == skin and page.get_attribute("html", "data-bs-theme") == theme, f"{label} skin")
                        if pname == "home":
                            smoke.check(page.locator("button.sheet-companion-bubble").is_visible(), f"{label} bubble visible")
                        else:
                            page.wait_for_selector(".companion-shell--page")
                        smoke.overflow(page, label)
                    if skin == "obsidian" and vname == "desktop":
                        page.goto(f"{base}/admin/index.php?preview_skin=obsidian")
                        page.click("button.sheet-companion-bubble")
                        drawer_open(page)
                        page.wait_for_selector("#sheet-drawer .companion-msg--assistant")
                        smoke.overflow(page, "home obsidian drawer open")
                        page.screenshot(path=str(OUT / "companion-obsidian-desktop.png"), full_page=False)
                        close_drawer(page)
            page.set_viewport_size(DESKTOP)

            # reduced motion: no bubble transition
            rm = browser.new_context(viewport=DESKTOP, reduced_motion="reduce")
            rmp = rm.new_page()
            rmp.on("console", lambda m: console.append(f"rm {m.type}: {m.text}") if m.type == "error" else None)
            login(rmp, base)
            rmp.goto(base + "/admin/index.php")
            dur = rmp.evaluate("getComputedStyle(document.querySelector('.sheet-companion-bubble')).transitionDuration")
            smoke.check(all(float(d.rstrip("s") or 0) == 0 for d in dur.split(",")), f"reduced motion: no bubble transition ({dur})")
            rm.close()

            smoke.check(foreign == [], f"third-party requests: {foreign[:5]}")
            smoke.check(console == [], f"console errors: {console[:5]}")

            # ---- shipped default: flag unset → companion.php 404, no bubble, bridge refuses
            stop(server)
            server, base = start_server(base_env)
            off = browser.new_context(viewport=DESKTOP)
            op = off.new_page()
            off_console: list[str] = []
            op.on("pageerror", lambda e: off_console.append(f"pageerror: {e}"))
            op.on("console", lambda m: off_console.append(m.text) if m.type == "error" and "404" not in m.text else None)
            login(op, base)
            r = op.goto(base + "/admin/companion.php")
            smoke.check(r is not None and r.status == 404, f"default flag: companion.php 404 ({r.status if r else None})")
            op.goto(base + "/admin/index.php")
            smoke.check(op.locator("[class*=companion-bubble]").count() == 0, "default flag: no bubble on Home")
            smoke.check(op.locator("script[src*='companion.js']").count() == 0, "default flag: companion.js not loaded")
            smoke.check(f"Ask {NAME}" not in op.content() and "Ask Companion" not in op.content(), "default flag: no Ask label")
            op.goto(f"{base}/admin/workbook.php?id={wb}")
            t = op.eval_on_selector_all("#sheet-drawer [role=tab]", "els => els.map(e => [e.dataset.tab, e.textContent.trim(), e.getAttribute('aria-disabled')])")
            smoke.check(t == [["row", "Row", None], ["history", "History", None], ["companion", "Companion is off", "true"]], f"default flag: third tab off ({t})")
            s, _ = bridge(base, "GET", "poll", poll_key)
            smoke.check(s == 503, f"default flag: bridge poll refused ({s})")
            smoke.check(off_console == [], f"default flag console errors: {off_console[:5]}")
            off.close()
            browser.close()
    finally:
        stop(server)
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
    raise SystemExit(main())
