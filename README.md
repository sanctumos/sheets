# Sanctum Sheets

Self-hosted, agent-first spreadsheets for the Sanctum Productivity Suite. Workbooks hold typed tables in an always-editable grid. Column formulas use names, not A1 references, and a filter-aware footer gives you sums. Sheets also has FTS5 search, revision history with optimistic locking, CSV import and export, read-only share links, and an agent **proposals** inbox: agents propose cell and row changes, and a human decides. PHP 8.3 + SQLite (WAL, FTS5). No framework.

- **Board:** [DSC Tasks project #89](https://tasks.decisionsciencecorp.com/admin/project.php?id=89) (`Sanctum Productivity Suite`)
- **Architecture & build plan:** Tasks Doc #2074 (working copy: [`docs/ARCHITECTURE.md`](docs/ARCHITECTURE.md)); operator view of the shipped app: [`docs/app-architecture.md`](docs/app-architecture.md)
- **Repo:** [github.com/sanctumos/sheets](https://github.com/sanctumos/sheets)

![Sheets grid in the hey skin](docs/screenshots/grid-hey-desktop.png)

*Workbook grid (`hey` skin). The Q4 pipeline workbook with typed columns (Text, Select chips, Number, Date) and a `=` Weighted formula column. Above the grid: the proposals banner and a toolbar with undo/redo, the name box (`C4`), the `fx` bar, and Filter · Sort. Below it: the `Sum` footer and the table tabs (Deals · Contacts).*

## Licensing

- **All code** in this repository is licensed under the **GNU Affero General Public License v3.0 or later (AGPL-3.0-or-later)**. See [LICENSE](LICENSE).
- **All other content** (documentation, screenshots and any other non-code material) is licensed under **Creative Commons Attribution-ShareAlike 4.0 International (CC BY-SA 4.0)**. See [LICENSE-DOCS](LICENSE-DOCS).

## Features

* **Workbooks, tables, grid:** a workbook holds tables (tabs). Each table has typed columns: Text, Number, Date, Checkbox and Select. The grid is **always editable** and has no Edit button. You get keyboard navigation, copy/paste of up to 1,000 rows, in-session undo, a record card for each row, and Trash with Restore.
* **Formulas:** one formula per column, written with column names (`= [Amount] * [Probability]`). It is evaluated on the server and stored as plain values, and formula cells are read-only. Ten functions: `SUM MIN MAX AVERAGE COUNT ROUND IF AND OR CONCAT`. Each column can have a footer aggregate (Sum / Count / Average / Min / Max) computed over the filtered rows.
* **Personal view:** Filter, Sort and Hide columns live in the URL and your browser. They are never saved to the workbook.
* **Search:** ⌘K runs SQLite FTS5 over workbook titles and row values, and opens a matching row at its cell.
* **History:** revisions are cut at meaningful points (session end, before risky operations, after structural changes, on accept). There is an A/B compare with rows named by their first-column value, and a whole-workbook *Restore as v{n}* that creates a new version. A stale write gets `409`.
* **CSV:** a one-screen import mapper (CSV/TSV, up to 10,000 rows, a revision is cut before every import). Export is UTF-8-BOM RFC 4180 with a CSV-injection guard.
* **Proposals:** agents send `± Cells` / `＋ Row` proposals. A human accepts, rejects (with a 15-minute undo) or opens **Edit & Accept**. Only humans can decide.
* **Agents:** three policy levels for each agent (`Read-only` · `Propose`, the default · `Full control`), plus per-workbook overrides, a proposals-per-hour cap and signed webhooks with an outbox.
* **Share:** one read-only public link per workbook. It shows **every column**, uses a neutral page that ignores skins, has a CSV download, and can expire or be turned off.
* **Companion (optional, off by default):** a pull-bridge chat. The server never calls an LLM.
* **Python:** [`sheets_sdk`](#python-sdk) (stdlib only) and an SMCP plugin with `sheets_reader` / `sheets_proposer` / `sheets_admin` / `companion_sheets` profiles.

How to use the UI: [docs/user-guide.md](docs/user-guide.md). Every doc: [docs/README.md](docs/README.md).

### Four Sanctum skins

`hey` (HEY Bold), `ledger` (Ledger & Ink), `brutalist` (Brutalist Signal) and `obsidian` (Obsidian Focus) are the same slugs as Calendar, Docs, Notes, Tasks, CRM and Invoicing. Each user picks one under *Settings → Appearance*, and admins set the site default. The public share page is deliberately neutral and ignores skins. The locked layout and tokens are in [`docs/VISUAL-SPEC.md`](docs/VISUAL-SPEC.md), and the decisions are in [`docs/ATHENA-UX-DECISIONS.md`](docs/ATHENA-UX-DECISIONS.md).

| ledger | brutalist | obsidian |
|---|---|---|
| ![Grid, ledger skin](docs/screenshots/grid-ledger-desktop.png) | ![Grid, brutalist skin](docs/screenshots/grid-brutalist-desktop.png) | ![Grid, obsidian skin](docs/screenshots/grid-obsidian-desktop.png) |

## Screenshots

| | |
|---|---|
| ![Home](docs/screenshots/home-hey-desktop.png) | ![Search](docs/screenshots/search-hey-desktop.png) |
| Home: workbooks list, Import CSV, + New workbook. | Search ⌘K: a row hit ("Cobalt expansion") plus actions. |
| ![Row drawer](docs/screenshots/drawer-row-hey-desktop.png) | ![History drawer](docs/screenshots/drawer-history-hey-desktop.png) |
| Drawer, Row tab: the record card for one row. Third tab reads "Companion is off". | Drawer, History tab: versions newest first, `Current` badge. |
| ![Personal view](docs/screenshots/grid-view-hey-desktop.png) | ![History compare](docs/screenshots/history-hey-desktop.png) |
| Personal view: filter chip `Stage: Won`, `1 hidden`, footer `Sum · 2 rows`. | History page: A/B compare v1 → v13 and Restore. |
| ![Import CSV](docs/screenshots/import-hey-desktop.png) | ![Proposals](docs/screenshots/proposals-hey-desktop.png) |
| Import CSV: name, type and Skip per column, then `Import 3 rows`. | Proposals inbox: `± Cells` cards with an old/new diff. |
| ![Agents](docs/screenshots/agents-hey-desktop.png) | ![Settings](docs/screenshots/settings-hey-desktop.png) |
| Agents: Read-only · Propose · Full control. | Settings → Appearance: four skins + site default. |
| ![Share modal](docs/screenshots/share-modal-hey-desktop.png) | ![Public share page](docs/screenshots/share-public-hey-desktop.png) |
| Share modal: "Everyone with the link sees **every column**." | Public share page (neutral; skins ignored). |
| ![Mobile home](docs/screenshots/home-hey-mobile.png) | ![Mobile grid](docs/screenshots/grid-hey-mobile.png) |
| Mobile Home with the bottom bar (Back · Search · New · Menu). | Mobile grid with the table picker (390×844). |

The captures come from local `php -S` runs of this repo on a throwaway SQLite DB (`tools/design-smoke/verify.py`), not from a public hostname. Visual E (does it look right) is Mark's call.

## Quick start (local)

```bash
composer install                                   # dev tooling (PHPUnit); the app has no runtime deps
export SHEETS_DB_PATH=$PWD/db/sheets.db            # default: ./db/sheets.db (schema migrates on first open)
php tools/bootstrap-admin.php --username=admin --email=you@example.com --password='…'
php -S 127.0.0.1:8765 -t public
# open http://127.0.0.1:8765/admin/login.php
```

`bootstrap-admin.php` is idempotent. It also reads `SHEETS_ADMIN_USERNAME` / `SHEETS_ADMIN_EMAIL` / `SHEETS_ADMIN_PASSWORD` or `--pass-file=`. Webhooks are delivered by `php tools/dispatch-outbox.php` (run it from cron). There is no hostname or deploy story yet: the app is local and on GitHub only until hosting is ordered.

### Tests

```bash
vendor/bin/phpunit --testsuite unit,integration
php -d pcov.enabled=1 vendor/bin/phpunit --coverage-text            # PCOV over public/includes
python3 -m venv .venv && .venv/bin/pip install -e '.[dev]'
.venv/bin/python -m pytest tests/python -q --cov=sheets_sdk --cov=smcp_plugin/sheets
python3 tools/design-smoke/verify.py                                # 4-skin release smoke (needs Playwright + Chrome)
php tools/contrast-check.php                                        # WCAG contrast rows for all four skins
```

`verify.py` runs the focused helpers (`verify_shell` / `_workspace` / `_proposals` / `_share` / `_companion`) and then the release matrix: 4 skins × 1280×800 and 390×844, once with the companion off and once with it on. Each pass starts its own `php -S` on a temp DB and kills it in `finally`. `tests/python/test_live_php_roundtrip.py` drives the SDK against an ephemeral `php -S`.

## Python SDK

```python
from sheets_sdk import SheetsClient, SheetsVersionConflictError

sheets = SheetsClient("http://127.0.0.1:8765", api_key="sht_…")   # urllib, no dependencies
sheets.search("cobalt")
rows = sheets.list_rows(table_id=7, sort="-amount", filters=["stage:any:Won"])
try:
    sheets.update_row(41, expected_version=5, cells={"amount": "4300"})
except SheetsVersionConflictError as e:
    print(e.live_row["version"])                   # re-read and retry
sheets.create_proposal(workbook_id=3, table_id=7, row_id=41, base_version=5,
                       cells={"amount": "5000"}, rationale="Signed at the new price")
```

Other exceptions: `SheetsFormulaReadOnlyError` (`422 formula.read_only`) and `SheetsRateLimitError` (`.retry_after`). `export_csv()` returns a binary download, and `CompanionBridgeClient` covers the pull bridge. Every endpoint is listed in [`docs/api.md`](docs/api.md).

### SMCP plugin

```bash
export SHEETS_API_BASE_URL=http://127.0.0.1:8765 SHEETS_SMCP_API_KEY=sht_… SHEETS_TOOL_PROFILE=sheets_proposer
python -m smcp_plugin.sheets.plugin --describe
python -m smcp_plugin.sheets.plugin call sheets__search '{"q": "acme"}'
```

The tools are `sheets__*`. The profiles `sheets_reader` ⊂ `sheets_proposer` (default) ⊂ `sheets_admin`, plus `companion_sheets`, line up with the policy levels. See [`smcp_plugin/sheets/README.md`](smcp_plugin/sheets/README.md) and [`docs/agent-policies.md`](docs/agent-policies.md).

## Companion (optional, off by default)

The companion ships **off**: `SHEETS_COMPANION_ENABLED` defaults to false, and `SHEETS_COMPANION_NAME` defaults to `Companion`. While it is off there is no bubble, the drawer's third tab reads "Companion is off", `/admin/companion.php` returns 404 and the bridge answers 503.

To turn it on, set `SHEETS_COMPANION_ENABLED=1`, optionally `SHEETS_COMPANION_NAME=…`, and `SHEETS_COMPANION_POLL_KEY` for the companion process. You then get an `Ask {name}` bubble on Home, Proposals, Agents and Settings, a `{name}` tab in the drawer, and a full-page chat at `/admin/companion.php`. A companion process that you run separately polls `/companion-bridge/api/v1/*`. The server never calls an LLM or makes an outbound request. The companion changes data only through its own agent account and policy (default `propose`).

## Status

App through P7 (docs, README, screenshots) is on `main` (local / GitHub only). Visual taste (**E**) is Mark's. Hosting / DNS not started.

## Docs

[`docs/README.md`](docs/README.md) · [`docs/user-guide.md`](docs/user-guide.md) · [`docs/api.md`](docs/api.md) · [`docs/agent-policies.md`](docs/agent-policies.md) · [`docs/app-architecture.md`](docs/app-architecture.md) · [`docs/ARCHITECTURE.md`](docs/ARCHITECTURE.md) · [`docs/VISUAL-SPEC.md`](docs/VISUAL-SPEC.md) · [`docs/ATHENA-UX-DECISIONS.md`](docs/ATHENA-UX-DECISIONS.md)
