#!/usr/bin/env python3
"""Design smoke for the public share page (/share.php) - VISUAL-SPEC §13.2, §16.6.

Run:  python3 tools/design-smoke/verify_share.py
      (or /root/projects/sanctum-tasks/.venv/bin/python tools/design-smoke/verify_share.py)

* Seeds a temp SQLite DB with one shared workbook: table "Deals" (text, number + Sum footer, select chips,
  checkbox, date, a formula column with an error row, an XSS-looking value) and table "Ledger" (1,050 rows).
* Starts `php -S 127.0.0.1:<ephemeral>` as a child of this script (docroot public/) and kills it in `finally`.
* 390x844 and 1280x800: HTTP 200, title visible, no admin chrome / data-skin-comp, accent on <html>,
  Download CSV, 0px page overflow (the table scrolls inside its box), grouped numbers, no console errors,
  no third-party requests. Click-to-sort cycles asc -> desc -> stored order with aria-sort.
* Row cap: Ledger renders 1,000 rows + "Showing 1,000 of 1,050 rows · Download CSV".
* Bad tokens -> identical 404 + the unavailable sentence. `&format=csv` -> attachment.
* Screenshots: build/design-smoke/share-mobile.png, share-desktop.png, share-404.png.
"""
from __future__ import annotations

import base64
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

from playwright.sync_api import sync_playwright

ROOT = Path(__file__).resolve().parents[2]
PUBLIC = ROOT / "public"
OUT = ROOT / "build" / "design-smoke"
UNAVAILABLE = "This link isn't available. It may have expired or been turned off."
TITLE = "Q3 Pipeline"

SEED_PHP = r"""
require $argv[1] . '/public/includes/share_page.php';
$db = sheetsGetDb();
$u = sheetsCreateUser(['username' => 'smoke', 'email' => 'smoke@example.invalid', 'password' => 'smoke-pass-123'], $db);
$wb = sheetsCreateWorkbook(['title' => $argv[2]], $u['id'], $db);
$deals = sheetsCreateTable($wb['id'], ['name' => 'Deals', 'expected_version' => 1], $u['id'], $db)['table']['id'];
$v = 2;
foreach ([
    ['name' => 'Company'],
    ['name' => 'Amount', 'col_type' => 'number', 'footer' => 'sum'],
    ['name' => 'Stage', 'col_type' => 'single_select', 'options' => [
        ['label' => 'Lead', 'slot' => 1], ['label' => 'Lost', 'slot' => 2], ['label' => 'Won', 'slot' => 3],
        ['label' => 'Proposal', 'slot' => 4], ['label' => 'Review', 'slot' => 5], ['label' => 'Hold', 'slot' => 6]]],
    ['name' => 'Signed', 'col_type' => 'checkbox', 'footer' => 'count'],
    ['name' => 'Close date', 'col_type' => 'date', 'footer' => 'max'],
    ['name' => 'Seats', 'col_type' => 'number'],
    ['name' => 'Per seat', 'col_type' => 'number', 'formula' => '= [Amount] / [Seats]'],
    ['name' => 'Notes'],
] as $def) {
    $v = sheetsCreateColumn($deals, $def + ['expected_version' => $v], $u['id'], $db)['workbook']['version'];
}
$rows = [
    ['Northwind Traders', '12000.50', 'Won', '1', '2026-03-04', '10', 'Renewal, multi-year'],
    ['Acme Corp', '4800', 'Proposal', '0', '2026-04-18', '0', 'Seats TBD (formula error shows empty)'],
    ['<script>alert(1)</script>', '250.75', 'Lead', '', '', '2', 'Escaped, never executed'],
    ['Globex', '1500000', 'Review', '1', '2026-02-11', '120', ''],
    ['Initech', '-320.5', 'Lost', '', '2026-01-30', '4', 'Refund'],
    ['Umbrella Health', '98000', 'Hold', '1', '2026-05-01', '40', 'Waiting on legal'],
    ['Bluth Company', '', 'Lead', '', '', '', ''],
];
foreach ($rows as $r) {
    sheetsCreateRow($deals, ['cells' => ['company' => $r[0], 'amount' => $r[1], 'stage' => $r[2], 'signed' => $r[3],
        'close-date' => $r[4], 'seats' => $r[5], 'notes' => $r[6]]], $u['id'], $db);
}
$v = sheetsRequireWorkbook($wb['id'], false, $db)['version'];
$ledger = sheetsCreateTable($wb['id'], ['name' => 'Ledger', 'expected_version' => $v], $u['id'], $db)['table']['id'];
$v = sheetsCreateColumn($ledger, ['name' => 'Entry', 'expected_version' => $v + 1], $u['id'], $db)['workbook']['version'];
sheetsCreateColumn($ledger, ['name' => 'Value', 'col_type' => 'number', 'expected_version' => $v], $u['id'], $db);
$cols = array_column(sheetsListColumns($ledger, $db), 'id', 'slug');
$now = sheetsUtcNow();
$db->beginTransaction();
$ins = $db->prepare('INSERT INTO sheet_rows (table_id, sort_order, version, created_at, updated_at) VALUES (:t, :s, 1, :n, :n)');
$cell = $db->prepare('INSERT INTO sheet_cells (row_id, column_id, value_text, created_at, updated_at) VALUES (:r, :c, :v, :n, :n)');
for ($i = 1; $i <= 1050; $i++) {
    $ins->execute([':t' => $ledger, ':s' => $i, ':n' => $now]);
    $rid = (int)$db->lastInsertId();
    $cell->execute([':r' => $rid, ':c' => $cols['entry'], ':v' => 'Entry ' . $i, ':n' => $now]);
    $cell->execute([':r' => $rid, ':c' => $cols['value'], ':v' => (string)($i * 1000), ':n' => $now]);
}
$db->commit();
$s = sheetsEnableShare($db, $u, $wb['id']);
$gone = sheetsCreateWorkbook(['title' => 'Gone'], $u['id'], $db);
$g = sheetsEnableShare($db, $u, $gone['id']);
sheetsTrashWorkbook($gone['id'], $u['id'], null, $db);
echo json_encode(['token' => $s['share_token'], 'trashed' => $g['share_token'],
    'csv' => base64_encode(sheetsExportCsv($deals, ['view' => 'all'], $db)['body'])]);
"""


def free_port() -> int:
    with socket.socket(socket.AF_INET, socket.SOCK_STREAM) as s:
        s.bind(("127.0.0.1", 0))
        return s.getsockname()[1]


def wait_up(base: str, proc: subprocess.Popen, timeout: float = 10.0) -> None:
    deadline = time.time() + timeout
    while time.time() < deadline:
        if proc.poll() is not None:
            raise RuntimeError("php -S exited early")
        try:
            with urllib.request.urlopen(base + "/api/health.php", timeout=1) as r:
                if json.loads(r.read().decode()).get("app") == "sanctum-sheets":
                    return
        except Exception:
            time.sleep(0.1)
    raise RuntimeError("php -S did not come up")


def check(cond: bool, msg: str, failures: list[str]) -> None:
    print(("  ok   " if cond else "  FAIL ") + msg)
    if not cond:
        failures.append(msg)


def first_col(page) -> list[str]:
    return page.eval_on_selector_all("table.share-table tbody tr", "rs => rs.map(r => r.cells[1].textContent)")


def main() -> int:
    OUT.mkdir(parents=True, exist_ok=True)
    tmp = Path(tempfile.mkdtemp(prefix="sheets-share-smoke-"))
    env = dict(os.environ)
    env.update({"SHEETS_DB_PATH": str(tmp / "sheets.db"), "SHEETS_RATE_LIMIT_SHARE_HTML": "1000"})
    seed = subprocess.run(["php", "-r", SEED_PHP, str(ROOT), TITLE], env=env, capture_output=True, text=True, check=False)
    if seed.returncode != 0:
        print(seed.stdout, seed.stderr, file=sys.stderr)
        shutil.rmtree(tmp, ignore_errors=True)
        return 2
    seeded = json.loads(seed.stdout)
    token = seeded["token"]
    admin_csv = base64.b64decode(seeded["csv"])

    port = free_port()
    base = f"http://127.0.0.1:{port}"
    server = subprocess.Popen(["php", "-S", f"127.0.0.1:{port}", "-t", str(PUBLIC)], env=env,
                              stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    failures: list[str] = []
    shots: list[Path] = []
    try:
        wait_up(base, server)
        url = f"{base}/share.php?token={token}"
        with sync_playwright() as p:
            browser = p.chromium.launch(channel="chrome", headless=True)
            try:
                for name, (w, h) in {"mobile": (390, 844), "desktop": (1280, 800)}.items():
                    print(f"[{name} {w}x{h}]")
                    ctx = browser.new_context(viewport={"width": w, "height": h}, locale="en-US",
                                              device_scale_factor=2 if name == "mobile" else 1)
                    page = ctx.new_page()
                    errors: list[str] = []
                    foreign: list[str] = []
                    dialogs: list[str] = []
                    page.on("console", lambda m: errors.append(m.text) if m.type == "error" else None)
                    page.on("pageerror", lambda e: errors.append(str(e)))
                    page.on("response", lambda r: errors.append(f"{r.status} {r.url}") if r.status >= 400 else None)
                    page.on("request", lambda r: foreign.append(r.url) if not (r.url.startswith(base) or r.url.startswith("data:")) else None)
                    page.on("dialog", lambda d: (dialogs.append(d.message), d.dismiss()))
                    resp = page.goto(url, wait_until="load")
                    check(resp is not None and resp.status == 200, "HTTP 200", failures)
                    page.wait_for_selector("html[data-share-ready='1']", timeout=10000)
                    check(page.locator("h1.share-title", has_text=TITLE).is_visible(), "title visible", failures)
                    check(page.locator("[data-skin-comp]").count() == 0, "no data-skin-comp", failures)
                    check("data-skin-comp" not in page.content(), "no data-skin-comp in markup", failures)
                    chrome = "nav, #sheet-drawer, #sheet-grid-scroll, .sheet-companion-bubble, #cmdk-modal, link[href*='skins/']"
                    check(page.locator(chrome).count() == 0, "no admin chrome / skin CSS", failures)
                    check(page.get_attribute("html", "style") == "--share-accent:#0047ff", "accent on <html>", failures)
                    check(page.get_attribute("html", "data-bs-theme") == "light", "data-bs-theme=light", failures)
                    check(page.locator("meta[name='robots'][content='noindex']").count() == 1, "robots meta", failures)
                    check(resp.headers.get("x-robots-tag") == "noindex, nofollow", "X-Robots-Tag", failures)
                    check(resp.headers.get("referrer-policy") == "no-referrer", "Referrer-Policy", failures)
                    check(resp.headers.get("cache-control") == "private, no-store", "Cache-Control", failures)
                    check(page.locator("a.share-download", has_text="Download CSV").is_visible(), "Download CSV visible", failures)
                    check(page.locator(".share-credit", has_text="Shared with Sanctum Sheets").is_visible(), "credit visible", failures)
                    check(page.locator(".share-updated").inner_text().startswith("Updated "), "Updated {date}", failures)
                    check(page.locator(".share-tab.is-active").inner_text() == "Deals", "first table active", failures)
                    check("t=deals" in page.url, f"URL rewritten to first table ({page.url})", failures)
                    overflow = page.evaluate("() => document.documentElement.scrollWidth - document.documentElement.clientWidth")
                    check(overflow == 0, f"page horizontal overflow {overflow}px", failures)
                    check(page.locator("table.share-table thead th").count() == 9, "row-number + 8 columns", failures)
                    nums = page.locator("tbody .share-num").all_inner_texts()
                    check("12,000.5" in nums and "12,000.50" not in nums and "1,500,000" in nums and "-320.5" in nums, f"grouped numbers {nums[:4]}", failures)
                    check(page.locator(".share-foot-value").first.inner_text() == "1,614,730.75", "Sum footer grouped", failures)
                    check(page.locator(".share-chip.share-chip--3", has_text="Won").count() == 1, "select chip slot 3", failures)
                    check(page.locator("td.share-cell-check").first.inner_text().startswith("✓"), "checkbox ✓", failures)
                    check(not dialogs and page.locator("td", has_text="<script>alert(1)</script>").count() == 1, "XSS value shown as text", failures)

                    stored = first_col(page)
                    th = page.locator("table.share-table thead th").nth(2)
                    btn = th.locator("button.share-sort")
                    btn.click()
                    asc = first_col(page)
                    check(th.get_attribute("aria-sort") == "ascending" and asc != stored and asc[0] == "Initech" and asc[-1] == "Bluth Company",
                          f"sort asc (empties last) {asc[:2]}…{asc[-1:]}", failures)
                    btn.click()
                    desc = first_col(page)
                    check(th.get_attribute("aria-sort") == "descending" and desc[0] == "Globex" and desc[-1] == "Bluth Company",
                          f"sort desc {desc[:2]}", failures)
                    check(page.locator("tbody tr").first.locator("td.share-rownum").inner_text() == "1", "row numbers follow the view", failures)
                    if name == "mobile":
                        btn.click()
                        check(th.get_attribute("aria-sort") is None and first_col(page) == stored, "third click = stored order", failures)
                    else:
                        page.locator("table.share-table thead th").nth(1).locator("button").click()
                        check(page.locator("th[aria-sort]").count() == 1 and th.get_attribute("aria-sort") is None,
                              "one aria-sort at a time", failures)
                        page.locator("table.share-table thead th").nth(1).locator("button").click()
                        page.locator("table.share-table thead th").nth(1).locator("button").click()
                    check(not errors, f"no console errors {errors[:3]}", failures)
                    check(not foreign, f"no third-party requests {foreign[:3]}", failures)
                    shot = OUT / f"share-{name}.png"
                    page.screenshot(path=str(shot), full_page=True)
                    shots.append(shot)
                    ctx.close()

                print("[row cap]")
                ctx = browser.new_context(viewport={"width": 1280, "height": 800}, locale="en-US")
                page = ctx.new_page()
                page.goto(f"{url}&t=ledger")
                page.wait_for_selector("html[data-share-ready='1']")
                check(page.locator("table.share-table tbody tr").count() == 1000, "1,000 rows rendered", failures)
                cap = page.locator("p.share-cap")
                check(cap.inner_text() == "Showing 1,000 of 1,050 rows · Download CSV", f"cap line '{cap.inner_text()}'", failures)
                check(cap.locator("a", has_text="Download CSV").count() == 1, "cap Download CSV is a link", failures)
                check(page.locator(".share-tab.is-active").inner_text() == "Ledger", "t= selects the table", failures)
                page.locator("table.share-table thead th").nth(2).locator("button").click()
                page.locator("table.share-table thead th").nth(2).locator("button").click()
                check(first_col(page)[0] == "Entry 1000", "sort works on 1,000 rendered rows", failures)
                ctx.close()

                print("[404]")
                ctx = browser.new_context(viewport={"width": 390, "height": 844}, device_scale_factor=2)
                page = ctx.new_page()
                resp = page.goto(f"{base}/share.php?token={'0' * 32}")
                check(resp is not None and resp.status == 404, "bad token 404", failures)
                check(page.locator("p.share-message").inner_text() == UNAVAILABLE, "unavailable sentence", failures)
                check(page.locator("nav, [data-skin-comp]").count() == 0, "404 has no admin chrome", failures)
                check(resp.headers.get("x-robots-tag") == "noindex, nofollow", "404 X-Robots-Tag", failures)
                ref = page.request.get(f"{base}/share.php?token={'0' * 32}").text()
                for label, tok in {"malformed": "not-a-token!", "trashed": seeded["trashed"], "short": "abc"}.items():
                    r = page.request.get(f"{base}/share.php?token={tok}")
                    check(r.status == 404 and r.text() == ref, f"{label} 404 identical", failures)
                shot = OUT / "share-404.png"
                page.screenshot(path=str(shot), full_page=True)
                shots.append(shot)

                print("[format=csv]")
                csv = page.request.get(f"{url}&format=csv")
                check(csv.status == 200, "csv 200", failures)
                check(csv.headers.get("content-type") == "text/csv; charset=utf-8", "csv content-type", failures)
                check(csv.headers.get("content-disposition") == 'attachment; filename="q3-pipeline-deals.csv"',
                      f"csv disposition {csv.headers.get('content-disposition')}", failures)
                check(csv.body() == admin_csv, "csv bytes == admin Export CSV (view=all)", failures)
                check(csv.body().startswith(b"\xef\xbb\xbf"), "csv BOM", failures)
                check(csv.headers.get("cache-control") == "private, no-store", "csv Cache-Control", failures)
                ctx.close()

                print("[download link]")
                ctx = browser.new_context(accept_downloads=True)
                page = ctx.new_page()
                page.goto(url)
                with page.expect_download() as dl:
                    page.locator("a.share-download").click()
                check(dl.value.suggested_filename == "q3-pipeline-deals.csv", f"download {dl.value.suggested_filename}", failures)
                ctx.close()
            finally:
                browser.close()
    finally:
        server.kill()
        server.wait(timeout=5)
        shutil.rmtree(tmp, ignore_errors=True)

    print()
    for s in shots:
        print(f"screenshot: {s}")
    if failures:
        print(f"\nFAILED ({len(failures)}):")
        for f in failures:
            print(f"  - {f}")
        return 1
    print("\nverify_share: all checks passed")
    return 0


if __name__ == "__main__":
    sys.exit(main())
