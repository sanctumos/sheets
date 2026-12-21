# Sheets SMCP plugin

These are MCP/SMCP tools for the Sanctum Sheets API, named `sheets__<command>`. Two separate controls apply: the active **profile** decides which tools an agent is shown, and the server's agent policy decides what the API key may actually do. Configure both.

## Setup

```bash
export SHEETS_API_BASE_URL=http://127.0.0.1:8080   # alias SHEETS_BASE_URL
export SHEETS_SMCP_API_KEY=<agent API key, sht_…>   # alias SHEETS_API_KEY
export SHEETS_TOOL_PROFILE=sheets_proposer          # default; matches the `propose` policy level
```

## Usage

```bash
python -m smcp_plugin.sheets.plugin --describe [--profile sheets_reader]
python -m smcp_plugin.sheets.plugin call sheets__search '{"q": "acme"}'
python -m smcp_plugin.sheets.plugin call sheets__list-rows '{"table_id": 7, "sort": "-amount", "filters": ["amount:gt:1000"]}'
```

From Python:

```python
from smcp_plugin.sheets.plugin import get_tools, call_tool
get_tools(profile="sheets_reader")
call_tool("sheets__create-proposal", {"workbook_id": 3, "table_id": 7, "row_id": 41, "base_version": 5,
                                      "cells": {"amount": "1300"}, "rationale": "Signed at the new price"})
```

`call_tool` never raises. It returns `{"status": "success", ...}` or `{"status": "error", "error_type": ...}`.

- A 409 version conflict comes back as `error_type: "version_conflict"` with `live_row` / `live_workbook` and `current_version` (plus `conflicts` for a multi-row delete).
- A write to a formula column comes back as `error_type: "formula_read_only"`.
- A 429 comes back as `error_type: "rate_limited"` with `retry_after`.

`export-csv` returns the CSV inline as `content_text`. `import-csv` / `preview-csv` take exactly one of `csv` (text), `csv_base64` (bytes) or `path` (a local file, uploaded as multipart).

## Profiles

| Profile | Matches policy | Tools (summary) |
|---|---|---|
| `sheets_reader` | `read_only` | health, search, list/get workbooks, revisions, tables, columns, rows, grid window, footers, validate-formula, CSV export, proposals (read) |
| `sheets_proposer` | `propose` (default) | reader + create/withdraw proposals (`cell_patch` / `row_patch`) |
| `sheets_admin` | `full_manage` / human admin | everything: workbook/table/column/row writes, batch writes, CSV import, snapshots, restores, leases, proposal decisions, shares, policies, users, audit log, webhooks, outbox |
| `companion_sheets` | companion lane | proposer + outbox polling; proposes cell/row patches and never silently overwrites |

Invariants:

- `sheets_reader ⊂ sheets_proposer ⊂ sheets_admin`.
- Only `sheets_admin` decides proposals, and the server additionally requires a human account.
- A tool outside the active profile is refused before any HTTP request.

[`manifest.json`](manifest.json) lists every profile's tools. The full matrix is in [docs/agent-policies.md](../../docs/agent-policies.md), and the HTTP surface is in [docs/api.md](../../docs/api.md).

## License

Code: AGPL-3.0-or-later ([LICENSE](../../LICENSE)). This README: CC BY-SA 4.0 ([LICENSE-DOCS](../../LICENSE-DOCS)).
