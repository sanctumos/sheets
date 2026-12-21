#!/usr/bin/env python3
"""Design smoke for the P5-3 Proposals inbox, Edit & Accept and Agents - VISUAL-SPEC §3, §5.12, §9, §11, §16.7, §17.

Run:  python3 tools/design-smoke/verify_proposals.py
      (or /root/projects/sanctum-tasks/.venv/bin/python tools/design-smoke/verify_proposals.py)

* Starts `php -S 127.0.0.1:<ephemeral>` as a child of this script (docroot public/) and kills it in `finally`.
* Seeds a temp SQLite DB in two phases: (1) bootstrap admin, two agents (Scout, Atlas), a typed workbook "Q4 pipeline"
  (Text, Select, Number, Date, Checkbox) - then the EMPTY inbox is checked; (2) pending proposals: ± Cells to accept,
  ± Cells to reject (+ "Tell Scout why"), a stale ± Cells (row moved since), ＋ Row from Atlas, a ± Row for
  Edit & Accept, and a long ± Cells (13 lines, clamped at 12).
* Checks: empty state copy + Agents link; card hooks (§2.5) and only `± Cells` / `± Row` / `＋ Row`; 3px rail; no bulk
  UI; stale → Accept disabled + Edit & Accept enabled; `Show all 13`; J/K focus; Accept collapses the card + Undo
  toast restores; Reject → "Tell Scout why" → Undo brings the card back (note cleared); Edit & Accept → record card
  draft with the banner and `Save & Accept` → saved; no proposal markers on grid cells; drawer still 3 tabs with the
  companion off; the Share modal still says "every column"; Agents: 3 segments + exact sentences, Full control confirm
  Cancel (reverts) / Confirm, Save policy, vertical radio list at 390px; 0px horizontal overflow on proposals and agents
  x 4 skins x 2 viewports (390x844, 1280x800); only same-origin requests; no console errors.
* Screenshots in build/design-smoke/: proposals-hey-desktop.png, proposals-hey-mobile.png,
  proposals-obsidian-desktop.png, agents-hey-desktop.png, agents-hey-mobile.png.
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
LABELS = ["Read-only", "Propose", "Full control"]
SENTENCES = [
    "Can read every workbook, change nothing.",
    "Can propose cell and row changes; nothing ships without a human yes.",
    "Can create, edit and save directly.",
]
FULL_CONFIRM = "This agent will change your tables without asking. A version is saved before its first change, so you can restore."
EMPTY = "No proposals waiting. Agents' suggested changes show up here."
SHOTS = ["proposals-hey-desktop.png", "proposals-hey-mobile.png", "proposals-obsidian-desktop.png",
         "agents-hey-desktop.png", "agents-hey-mobile.png"]

SEED_BASE_PHP = r"""
require $argv[1] . '/public/includes/workbooks.php';
require_once $argv[1] . '/public/includes/proposals.php';
$db = sheetsGetDb();
$admin = sheetsGetUserById((int)$db->query("SELECT id FROM users WHERE username = 'mark'")->fetchColumn(), $db);
$scout = sheetsCreateUser(['username' => 'scout', 'display_name' => 'Scout', 'email' => 'scout@example.invalid', 'account_type' => 'agent'], $db);
$atlas = sheetsCreateUser(['username' => 'atlas', 'display_name' => 'Atlas', 'email' => 'atlas@example.invalid', 'account_type' => 'agent'], $db);
$made = sheetsCreateWorkbookForUi($admin['id'], 'Q4 pipeline', $db);
$wb = $made['workbook']['id'];
$t = $made['table']['id'];
$v = fn () => sheetsRequireWorkbook($wb, false, $db)['version'];
sheetsUpdateTable($t, ['name' => 'Deals', 'expected_version' => $v()], $admin['id'], $db);
$cols = ['name' => $made['column']['id']];
foreach ([['Stage', 'single_select', ['options' => [['label' => 'Won', 'slot' => 3], ['label' => 'Lost', 'slot' => 1], ['label' => 'Open', 'slot' => 5]]]],
          ['Amount', 'number', []], ['Probability', 'number', []], ['Close', 'date', []], ['Signed', 'checkbox', []]] as [$n, $ty, $x]) {
    $cols[strtolower($n)] = sheetsCreateColumn($t, ['name' => $n, 'col_type' => $ty, 'expected_version' => $v()] + $x, $admin['id'], $db)['column']['id'];
}
sheetsUpdateRow($made['row']['id'], ['cells' => ['name' => 'Acme renewal', 'stage' => 'Open', 'amount' => '12000', 'probability' => '0.6', 'close' => '2026-11-30'], 'expected_version' => 1], $admin['id'], $db);
$rows = ['acme' => $made['row']['id']];
foreach (['birch' => 'Birch & Co', 'cobalt' => 'Cobalt expansion', 'delta' => 'Delta pilot', 'echo' => 'Echo services'] as $k => $name) {
    $rows[$k] = sheetsCreateRow($t, ['cells' => ['name' => $name, 'stage' => 'Open', 'amount' => '4000', 'probability' => '0.5', 'close' => '2026-12-02']], $admin['id'], $db)['id'];
}
for ($i = 1; $i <= 7; $i++) {
    $cols["note$i"] = sheetsCreateColumn($t, ['name' => "Note $i", 'expected_version' => $v()], $admin['id'], $db)['column']['id'];
}
sheetsSnapshotWorkbook($wb, ['change_summary' => 'Kickoff numbers'], $admin['id'], $db);
$key = sheetsCreateApiKey($scout['id'], 'scout', [], 'standard', $db);
$db->prepare('UPDATE api_keys SET last_used_at = :t WHERE user_id = :u')->execute([':t' => gmdate('Y-m-d\TH:i:s\Z', time() - 3 * 3600), ':u' => $scout['id']]);
echo json_encode(['workbook' => $wb, 'table' => $t, 'cols' => $cols, 'rows' => $rows, 'scout' => $scout['id'], 'atlas' => $atlas['id']]);
"""

SEED_PROPOSALS_PHP = r"""
require $argv[1] . '/public/includes/proposals.php';
$db = sheetsGetDb();
$s = json_decode($argv[2], true);
$admin = sheetsGetUserById((int)$db->query("SELECT id FROM users WHERE username = 'mark'")->fetchColumn(), $db);
$scout = sheetsGetUserById($s['scout'], $db);
$atlas = sheetsGetUserById($s['atlas'], $db);
$wb = $s['workbook']; $t = $s['table']; $rows = $s['rows'];
$mk = function (array $agent, ?int $rowId, array $cells, string $type, string $why) use ($db, $wb, $t) {
    $in = ['proposal_type' => $type, 'workbook_id' => $wb, 'table_id' => $t, 'cells' => $cells, 'rationale' => $why];
    if ($rowId !== null) { $in += ['row_id' => $rowId, 'base_version' => sheetsRequireRow($rowId, $db)['version']]; }
    $p = sheetsSubmitProposal($agent, $in, $db);
    usleep(1100000); // distinct created_at seconds: the queue is oldest first
    return $p['id'];
};
$out = [];
$out['accept'] = $mk($scout, $rows['acme'], ['close' => '2026-12-15', 'probability' => '0.8'], 'cell_patch', 'Close date moved per the customer’s email.');
$out['reject'] = $mk($scout, $rows['cobalt'], ['amount' => '99000'], 'cell_patch', 'Looks like a typo in the amount; the order form says 99k.');
$out['stale'] = $mk($scout, $rows['birch'], ['stage' => 'Won'], 'cell_patch', 'Signed yesterday.');
$out['new'] = $mk($atlas, null, ['name' => 'Foxtrot upsell', 'stage' => 'Open', 'amount' => '2500', 'close' => '2027-01-15'], 'row_patch', '');
$out['edit'] = $mk($scout, $rows['delta'], ['stage' => 'Won', 'signed' => '1', 'amount' => '5200'], 'row_patch', 'Pilot converted; amount per the signed quote.');
$long = ['probability' => '0.9'];
for ($i = 1; $i <= 7; $i++) { $long["note-$i"] = "Follow-up item $i from the quarterly review"; }
$long += ['stage' => 'Won', 'amount' => '8800', 'close' => '2027-02-01', 'signed' => '1', 'name' => 'Echo services (renewed)'];
$out['long'] = $mk($scout, $rows['echo'], $long, 'row_patch', str_repeat('A long rationale that keeps going past one line. ', 5));
// Make `stale` stale: the row moves after the proposal.
$row = sheetsRequireRow($rows['birch'], $db);
sheetsUpdateRow($rows['birch'], ['cells' => ['amount' => '4100'], 'expected_version' => $row['version']], $admin['id'], $db);
echo json_encode($out);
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


def card(pid: int) -> str:
    return f"article.sheet-proposal[data-proposal-id='{pid}']"


def toast_text(page: Page) -> str:
    loc = page.locator("#sheet-toast .sheet-toast__msg")
    return loc.inner_text().strip() if loc.count() else ""


def api_json(page: Page, base: str, path: str) -> dict:
    r = page.request.get(base + path)
    return r.json()


def main() -> int:
    OUT.mkdir(parents=True, exist_ok=True)
    tmp = Path(tempfile.mkdtemp(prefix="sheets-proposals-smoke-"))
    env = dict(os.environ, SHEETS_DB_PATH=str(tmp / "sheets.db"))
    server: subprocess.Popen | None = None
    smoke = Smoke()
    try:
        php([str(ROOT / "tools/bootstrap-admin.php"), f"--username={ADMIN_USER}", "--email=mark@example.invalid", f"--password={ADMIN_PASS}"], env)
        seed_file = tmp / "seed.php"
        seed_file.write_text("<?php\n" + SEED_BASE_PHP)
        seed = json.loads(php([str(seed_file), str(ROOT)], env))
        wb, cols, rows = seed["workbook"], seed["cols"], seed["rows"]

        port = free_port()
        base = f"http://127.0.0.1:{port}"
        server = subprocess.Popen(["php", "-S", f"127.0.0.1:{port}", "-t", str(PUBLIC)], env=env,
                                  stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        wait_for(base, server)

        with sync_playwright() as p:
            browser = p.chromium.launch(channel="chrome", headless=True)
            ctx = browser.new_context(viewport=DESKTOP)
            page = ctx.new_page()
            console: list[str] = []
            foreign: list[str] = []
            page.on("console", lambda m: console.append(f"{m.type}: {m.text}") if m.type == "error" else None)
            page.on("pageerror", lambda e: console.append(f"pageerror: {e}"))
            page.on("request", lambda r: foreign.append(r.url) if not (r.url.startswith(base) or r.url.startswith("data:")) else None)

            page.goto(base + "/admin/login.php")
            page.fill("#username", ADMIN_USER)
            page.fill("#password", ADMIN_PASS)
            page.click("button[type=submit]")
            page.wait_for_load_state("networkidle")

            # ---- phase 1: the empty inbox
            r = page.goto(base + "/admin/proposals.php")
            smoke.check(r is not None and r.status == 200, "proposals page 200")
            smoke.check(page.locator("h1.page-header__title").inner_text().strip() == "Proposals", "header Proposals")
            smoke.check(page.inner_text("[data-proposals-count]").strip() == "0 waiting", "muted count 0 waiting")
            empty = page.locator("[data-empty='proposals']")
            smoke.check(empty.is_visible() and EMPTY in empty.inner_text(), "empty state copy")
            smoke.check(empty.locator("a[href='/admin/agents.php']").inner_text().strip() == "Agents", "empty state links to Agents")
            smoke.check(page.locator("article.sheet-proposal").count() == 0, "no cards when empty")
            smoke.check(page.locator("[class*=companion-bubble]").count() == 0, "no companion bubble")
            smoke.overflow(page, "proposals empty 1280")
            page.set_viewport_size(MOBILE)
            smoke.overflow(page, "proposals empty 390")
            page.set_viewport_size(DESKTOP)

            # ---- phase 2: seed proposals
            seed2_file = tmp / "seed2.php"
            seed2_file.write_text("<?php\n" + SEED_PROPOSALS_PHP)
            pids = json.loads(php([str(seed2_file), str(ROOT), json.dumps(seed)], env))
            page.goto(base + "/admin/proposals.php")
            page.wait_for_selector("article.sheet-proposal")
            n = page.locator("article.sheet-proposal").count()
            smoke.check(n == 6, f"6 cards ({n})")
            smoke.check(page.inner_text("[data-proposals-count]").strip() == "6 waiting", "count 6 waiting")
            smoke.check(not page.locator("[data-empty='proposals']").is_visible(), "empty state hidden")
            order = page.eval_on_selector_all("article.sheet-proposal", "els => els.map(e => +e.dataset.proposalId)")
            smoke.check(order == [pids[k] for k in ("accept", "reject", "stale", "new", "edit", "long")], f"oldest first {order}")
            types = set(page.eval_on_selector_all(".sheet-proposal__type", "els => els.map(e => e.textContent.trim())"))
            smoke.check(types == {"± Cells", "± Row", "＋ Row"}, f"only the three card types {types}")
            hooks = page.eval_on_selector_all("article.sheet-proposal", """els => els.every(e => ['proposalId','proposalType','workbookId','baseVersion','stale'].every(k => k in e.dataset) && e.hasAttribute('data-row-id')
                && ['cell_patch','row_patch'].includes(e.dataset.proposalType) && ['0','1'].includes(e.dataset.stale))""")
            smoke.check(hooks, "card hooks §2.5")
            smoke.check(page.locator(card(pids["new"])).get_attribute("data-row-id") == "", "＋ Row has an empty data-row-id")
            smoke.check(page.locator(card(pids["new"]) + " .sheet-proposal__base").count() == 0, "＋ Row omits based on row v")
            smoke.check(page.locator(card(pids["accept"]) + " .sheet-proposal__base").inner_text().startswith("based on row v"), "based on row v{n}")
            smoke.check(page.locator(card(pids["new"]) + " .sheet-proposal__target").inner_text().strip() == "→ Q4 pipeline / Deals · new row", "new row target")
            smoke.check(page.locator(card(pids["accept"]) + " .sheet-proposal__target").inner_text().strip() == "→ Q4 pipeline / Deals · “Acme renewal”", "row target names the first column")
            smoke.check(page.locator(card(pids["accept"]) + " .sheet-agent-chip").inner_text().strip() == "Agent", "Agent chip")
            rail = page.evaluate(f"getComputedStyle(document.querySelector(\"{card(pids['accept'])}\")).borderLeftWidth")
            smoke.check(rail == "3px", f"3px proposal rail ({rail})")
            shadow = page.evaluate(f"getComputedStyle(document.querySelector(\"{card(pids['accept'])}\")).boxShadow")
            smoke.check(shadow not in ("none", ""), f"HEY stamp on proposal cards ({shadow})")
            rat = page.locator(card(pids["long"]) + " .sheet-proposal__rationale")
            smoke.check(len(rat.inner_text().strip().strip("“”")) <= 140 and len(rat.get_attribute("title") or "") > 140, "rationale one line ≤ 140 + full title")
            # no bulk anything
            smoke.check(page.locator("#sheet-proposals input[type=checkbox]").count() == 0, "no checkboxes")
            body = page.inner_text("#sheet-proposals")
            smoke.check(all(w not in body for w in ("Accept all", "Reject all", "Select all")), "no Accept all / Reject all / Select all")
            # stale
            st = card(pids["stale"])
            smoke.check(page.get_attribute(st, "data-stale") == "1", "stale card data-stale=1")
            smoke.check(page.locator(st + " [data-stale-text]").inner_text().startswith("Row changed since this proposal (v"), "stale ▲ line")
            smoke.check(page.locator(st + " [data-proposal-action=accept]").is_disabled(), "stale: Accept disabled")
            smoke.check("Edit & Accept" in (page.get_attribute(st + " [data-proposal-action=accept]", "title") or ""), "stale: Accept title explains")
            smoke.check(page.locator(st + " [data-proposal-action=edit]").is_enabled() and page.get_attribute(st + " [data-proposal-action=edit]", "aria-disabled") is None, "stale: Edit & Accept enabled")
            # Show all 13
            lc = card(pids["long"])
            smoke.check(page.locator(lc + " tr.sheet-diff__row:visible").count() == 12, "long diff clamped at 12")
            page.click(lc + " [data-show-all]")
            smoke.check(page.locator(lc + " tr.sheet-diff__row:visible").count() == 13, "Show all 13 unclamps")
            # J / K
            page.locator("h1.page-header__title").click()
            page.keyboard.press("j")
            smoke.check(page.evaluate("document.activeElement.dataset.proposalId") == str(pids["accept"]), "J focuses the first card")
            page.keyboard.press("j")
            smoke.check(page.evaluate("document.activeElement.dataset.proposalId") == str(pids["reject"]), "J moves to the next card")
            page.keyboard.press("k")
            smoke.check(page.evaluate("document.activeElement.dataset.proposalId") == str(pids["accept"]), "K moves back")
            ctxj = json.loads(page.get_attribute("#sheet-main", "data-companion-context"))
            smoke.check(ctxj.get("focused_proposal_id") == pids["accept"] and ctxj.get("page") == "proposals", "context tracks the focused card")
            page.screenshot(path=str(OUT / "proposals-hey-desktop.png"), full_page=True)

            # Accept (A on the focused card) → collapses, Undo toast → restores
            page.keyboard.press("a")
            page.wait_for_selector(card(pids["accept"]), state="detached", timeout=8000)
            smoke.check(page.inner_text("[data-proposals-count]").strip() == "5 waiting", "count after accept")
            smoke.check(toast_text(page).startswith("Accepted scout's proposal"), f"accept toast ({toast_text(page)})")
            row = api_json(page, base, f"/api/get-row.php?id={rows['acme']}")["row"]
            smoke.check(row["cells"][str(cols["close"])] == "2026-12-15", "accept applied the patch")
            smoke.overflow(page, "proposals 1280 with toast")
            page.click("#sheet-toast [data-toast-undo]")
            page.wait_for_function("(document.querySelector('#sheet-toast .sheet-toast__msg')||{}).textContent && document.querySelector('#sheet-toast .sheet-toast__msg').textContent.startsWith('Restored v')", timeout=8000)
            row = api_json(page, base, f"/api/get-row.php?id={rows['acme']}")["row"]
            smoke.check(row["cells"][str(cols["close"])] == "2026-11-30", "Undo restored the pre-accept revision")

            # Reject (R) → Tell Scout why → Undo
            page.locator(card(pids["reject"])).focus()
            page.keyboard.press("r")
            page.wait_for_selector(card(pids["reject"]), state="detached", timeout=8000)
            smoke.check(toast_text(page) == "Rejected Scout’s proposal.", f"reject toast ({toast_text(page)})")
            note = page.locator("#sheet-toast .sheet-toast__note-input")
            smoke.check(note.count() == 1 and note.get_attribute("placeholder") == "Tell Scout why", "Tell Scout why field")
            smoke.check(page.locator("#sheet-toast [data-toast-undo]").count() == 1, "reject toast has Undo")
            smoke.overflow(page, "reject toast 1280")
            note.fill("The order form says 9,900 — not 99k.")
            note.press("Enter")
            page.wait_for_function("(document.querySelector('#sheet-toast .sheet-toast__msg')||{}).textContent === 'Sent to Scout.'", timeout=8000)
            prop = api_json(page, base, f"/api/get-proposal.php?id={pids['reject']}")["proposal"]
            smoke.check(prop["status"] == "rejected" and prop["review_note"] == "The order form says 9,900 — not 99k.", "review_note saved")
            page.click("#sheet-toast [data-toast-undo]")
            page.wait_for_selector(card(pids["reject"]), timeout=8000)
            prop = api_json(page, base, f"/api/get-proposal.php?id={pids['reject']}")["proposal"]
            smoke.check(prop["status"] == "pending" and prop["review_note"] == "", "Undo reject: pending again, note cleared")
            smoke.check(page.inner_text("[data-proposals-count]").strip() == "5 waiting", "count after undo reject")

            # Edit & Accept → record card draft → Save & Accept
            page.click(card(pids["edit"]) + " [data-proposal-action=edit]")
            page.wait_for_selector("#sheet-drawer.show #sheet-row-card[data-review]", timeout=10000)
            banner = page.inner_text("#sheet-review-banner").replace("\n", " ")
            smoke.check(banner.startswith("Reviewing Scout’s proposal — Save & Accept keeps your edits; Discard returns it to Proposals."), f"review banner ({banner})")
            smoke.check(page.locator("#sheet-row-card [data-card=save-accept]").inner_text().strip() == "Save & Accept", "card primary reads Save & Accept")
            smoke.check(page.locator("#sheet-row-card [data-card=save-accept]").evaluate("e => e.classList.contains('btn-primary')"), "Save & Accept is primary")
            smoke.check(page.input_value(f"#card-f-{cols['amount']}") == "5200", "draft prefilled with the proposal's value")
            smoke.check(page.locator(f"#sheet-grid td.sheet-cell[data-column-id='{cols['amount']}']").evaluate_all("els => els.every(e => !/proposal/i.test(e.outerHTML))"), "no proposal markers on grid cells")
            tabs = page.eval_on_selector_all("#sheet-drawer [role=tab]", "els => els.map(e => [e.dataset.tab, e.getAttribute('aria-disabled')])")
            smoke.check(tabs == [["row", None], ["history", None], ["companion", "true"]], f"drawer still 3 tabs, companion off {tabs}")
            page.fill(f"#card-f-{cols['amount']}", "5400")
            page.click("#sheet-row-card [data-card=save-accept]")
            page.wait_for_url(f"**/admin/workbook.php?id={wb}&row={rows['delta']}*", timeout=10000)
            page.wait_for_selector("#sheet-grid td.sheet-cell[data-active='1']")
            row = api_json(page, base, f"/api/get-row.php?id={rows['delta']}")["row"]
            smoke.check(row["cells"][str(cols["amount"])] == "5400" and row["cells"][str(cols["stage"])] == "Won", "Save & Accept saved your edits")
            prop = api_json(page, base, f"/api/get-proposal.php?id={pids['edit']}")["proposal"]
            smoke.check(prop["status"] == "accepted", "Edit & Accept accepted the proposal")
            smoke.check(toast_text(page).startswith("Accepted scout's proposal"), f"toast after Save & Accept ({toast_text(page)})")
            share = page.locator("#sheet-share-modal [data-share-facts]").inner_html()
            smoke.check("Everyone with the link sees <strong>every column</strong>." in share, "Share modal keeps the every-column sentence")
            # Discard returns to Proposals without deciding
            page.goto(f"{base}/admin/workbook.php?id={wb}&proposal={pids['stale']}")
            page.wait_for_selector("#sheet-drawer.show #sheet-row-card[data-review]", timeout=10000)
            smoke.check(page.locator("#sheet-row-card .sheet-review-stale").count() == 1, "stale draft shows the ▲ line")
            page.click("#sheet-review-banner [data-card=discard]")
            page.wait_for_url(f"**/admin/proposals.php?wb={wb}", timeout=10000)
            smoke.check(page.locator(card(pids["stale"])).count() == 1, "Discard leaves the proposal pending")
            smoke.check("Showing proposals for “Q4 pipeline”" in page.inner_text(".sheet-proposals-filter"), "?wb filter line")

            # ---- Agents
            r = page.goto(base + "/admin/agents.php")
            smoke.check(r is not None and r.status == 200, "agents page 200")
            agents = page.locator("article.sheet-agent")
            smoke.check(agents.count() == 2, f"one row per agent ({agents.count()})")
            agent_shadow = page.evaluate("getComputedStyle(document.querySelector('article.sheet-agent')).boxShadow")
            smoke.check(agent_shadow not in ("none", ""), f"HEY stamp on agent rows ({agent_shadow})")
            sid = seed["scout"]
            row_sel = f"article.sheet-agent[data-agent-id='{sid}']"
            labels = page.eval_on_selector_all(row_sel + " .sheet-policy__name", "els => els.map(e => e.textContent.trim())")
            smoke.check(labels == LABELS, f"three labels {labels}")
            sentences = page.eval_on_selector_all(row_sel + " input[name=level]", "els => els.map(e => e.dataset.sentence)")
            smoke.check(sentences == SENTENCES, "three exact sentences")
            smoke.check(page.inner_text(row_sel + " [data-policy-sentence]").strip() == SENTENCES[1], "Propose sentence by default")
            smoke.check("Last active" in page.inner_text(row_sel + " [data-last-activity]"), "last activity from the API key")
            page.click(f"label[for='agent-{sid}-read_only']")
            smoke.check(page.inner_text(row_sel + " [data-policy-sentence]").strip() == SENTENCES[0], "sentence restates Read-only")
            page.click(f"label[for='agent-{sid}-full_manage']")
            page.wait_for_selector("#sheet-confirm-modal.show")
            smoke.check(page.inner_text("#sheet-confirm-text").strip() == FULL_CONFIRM, "Full control confirm copy")
            smoke.check(page.get_attribute("body", "data-sheet-overlay") == "open", "confirm sets overlay open")
            page.screenshot(path=str(OUT / "agents-confirm-hey-desktop.png"), full_page=False)
            page.click("#sheet-confirm-modal [data-bs-dismiss=modal].btn-outline-secondary")
            page.wait_for_function("!document.querySelector('#sheet-confirm-modal').classList.contains('show')")
            checked = page.eval_on_selector(row_sel + " input[name=level]:checked", "e => e.value")
            smoke.check(checked == "read_only", f"Cancel reverts the segment ({checked})")
            smoke.check(page.inner_text(row_sel + " [data-policy-sentence]").strip() == SENTENCES[0], "Cancel restores the sentence")
            page.click(f"label[for='agent-{sid}-full_manage']")
            page.wait_for_selector("#sheet-confirm-modal.show")
            page.click("#sheet-confirm-go")
            page.wait_for_function("!document.querySelector('#sheet-confirm-modal').classList.contains('show')")
            smoke.check(page.eval_on_selector(row_sel + " input[name=level]:checked", "e => e.value") == "full_manage", "Confirm keeps Full control")
            smoke.check(page.inner_text(row_sel + " [data-policy-sentence]").strip() == SENTENCES[2], "Full control sentence")
            page.click(row_sel + " .sheet-agent__scope summary")
            page.fill(f"#agent-max-{sid}", "40")
            page.click(row_sel + " [data-save-policy]")
            page.wait_for_load_state("networkidle")
            smoke.check("Saved Scout’s policy: Full control." in page.inner_text("#sheet-toast"), "Save policy toast")
            smoke.check(page.get_attribute(row_sel, "data-level") == "full_manage", "saved level is Full control")
            pol = api_json(page, base, f"/api/get-agent-policy.php?agent_user_id={sid}")["policy"]
            smoke.check(pol["level"] == "full_manage" and pol["max_proposals_per_hour"] == 40, f"policy saved via the API ({pol})")
            page.screenshot(path=str(OUT / "agents-hey-desktop.png"), full_page=True)
            # Below 768px: a vertical radio list with the same labels and sentences
            page.set_viewport_size(MOBILE)
            page.goto(base + "/admin/agents.php")
            radios = page.locator(row_sel + " input[name=level]")
            smoke.check(all(radios.nth(i).is_visible() for i in range(3)), "radios visible at 390px")
            boxes = [page.locator(row_sel + f" [data-level-opt='{lv}']").bounding_box() for lv in ("read_only", "propose", "full_manage")]
            smoke.check(all(b is not None for b in boxes) and boxes[0]["y"] < boxes[1]["y"] < boxes[2]["y"] and abs(boxes[0]["x"] - boxes[2]["x"]) < 2, "vertical radio list at 390px")
            opt_sent = page.eval_on_selector_all(row_sel + " .sheet-policy__opt-sentence", "els => els.filter(e => e.offsetParent !== null).map(e => e.textContent.trim())")
            smoke.check(opt_sent == SENTENCES, "mobile list shows each sentence")
            page.click(f"label[for='agent-{seed['atlas']}-read_only']")
            smoke.check(page.eval_on_selector(f"article.sheet-agent[data-agent-id='{seed['atlas']}'] input[name=level]:checked", "e => e.value") == "read_only", "mobile radio selects")
            smoke.overflow(page, "agents 390")
            page.screenshot(path=str(OUT / "agents-hey-mobile.png"), full_page=True)
            page.goto(base + "/admin/proposals.php")
            page.wait_for_selector("article.sheet-proposal")
            smoke.overflow(page, "proposals 390")
            page.screenshot(path=str(OUT / "proposals-hey-mobile.png"), full_page=True)
            page.set_viewport_size(DESKTOP)

            # ---- geometry: proposals + agents x 4 skins x 2 viewports
            for skin in SKINS:
                theme = "dark" if skin == "obsidian" else "light"
                for vp, vname in VIEWPORTS:
                    page.set_viewport_size(vp)
                    for path, pname in (("/admin/proposals.php", "proposals"), ("/admin/agents.php", "agents")):
                        r = page.goto(f"{base}{path}?preview_skin={skin}")
                        label = f"{pname} {skin} {vname}"
                        smoke.check(r is not None and r.status == 200, f"{label} status")
                        smoke.check(page.get_attribute("html", "data-skin-comp") == skin and page.get_attribute("html", "data-bs-theme") == theme, f"{label} skin")
                        if pname == "proposals":
                            page.click("#sheet-proposals-decided summary")
                        smoke.overflow(page, label)
                        if pname == "proposals":
                            rail = page.evaluate("getComputedStyle(document.querySelector('article.sheet-proposal')).borderLeftWidth")
                            smoke.check(rail == "3px", f"{label} rail 3px ({rail})")
                        if skin == "obsidian" and vname == "desktop" and pname == "proposals":
                            page.screenshot(path=str(OUT / "proposals-obsidian-desktop.png"), full_page=True)
            page.set_viewport_size(DESKTOP)

            # reduced motion: no collapse transition
            rm = browser.new_context(viewport=DESKTOP, reduced_motion="reduce")
            rmp = rm.new_page()
            rmp.on("console", lambda m: console.append(f"rm {m.type}: {m.text}") if m.type == "error" else None)
            rmp.goto(base + "/admin/login.php")
            rmp.fill("#username", ADMIN_USER)
            rmp.fill("#password", ADMIN_PASS)
            rmp.click("button[type=submit]")
            rmp.wait_for_load_state("networkidle")
            rmp.goto(base + "/admin/proposals.php")
            dur = rmp.evaluate("getComputedStyle(document.querySelector('article.sheet-proposal')).transitionDuration")
            smoke.check(all(float(d.rstrip("s") or 0) == 0 for d in dur.split(",")), f"reduced motion: no card transition ({dur})")
            rm.close()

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
