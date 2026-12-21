# Sanctum Sheets — HTTP API

Every endpoint is a flat `.php` file under `/api/`. The companion pull bridge lives under `/companion-bridge/api/v1/`. The Python client for all of this is [`sheets_sdk`](#python-sdk). The SMCP tools are in [`smcp_plugin/sheets`](../smcp_plugin/sheets/README.md), and the profiles are described in [agent-policies.md](agent-policies.md#smcp-tool-profiles). How it fits together: [app-architecture.md](app-architecture.md).

## Conventions

| | |
|---|---|
| **Auth** | `X-API-Key: sht_…` or `Authorization: Bearer sht_…` (`sht_` + 48 lowercase hex). Keys in the query string are rejected with `400 auth.query_key_rejected`. Browser sessions also work, and session writes need a CSRF token. A human's hidden companion-bridge token is refused on `/api/*` (`403 auth.forbidden`). |
| **Bodies** | `POST` takes a JSON object (or form fields). `GET` takes query parameters. Booleans accept `true/false/1/0`. `import-csv` / `preview-csv` also take `multipart/form-data` with a `file` field. |
| **Success** | `{"success": true, <payload keys…>, "data": {<same payload>}, "meta": {…}}`. Listings add `meta.count`. Created resources answer `201`. |
| **Error** | `{"success": false, "error": "<message>", "error_object": {"code": "row.not_found", "message": "…", "details": {…}}, <extra keys…>}` |
| **`health.php`** | This is the one unenveloped endpoint: `{"status":"ok","app":"sanctum-sheets","version":…,"db_ok":true,"fts5_ok":true}`. It returns `503` with `status: "error"` when the DB or FTS5 is unavailable. |
| **Cells** | `cells` is an object keyed by **column id or column slug**: `{"amount": "1200", "12": "Won"}`. Values are type-checked for the column (`text`, `number`, `date` = `YYYY-MM-DD`, `checkbox` = `1`/`0`, `single_select` = one of the options). |
| **CSV** | `export-csv.php` is the one binary endpoint. It returns `text/csv` (UTF-8 with BOM, CRLF, RFC 4180, formula-injection guard), not JSON. Its errors are still JSON. |
| **Timestamps** | UTC, ISO-8601. |

### Status codes

| Status | Meaning | SDK exception |
|---|---|---|
| `400` | Validation (`validation.*`), malformed JSON (`request.invalid_json`), query-string key (`auth.query_key_rejected`) | `SheetsApiError` |
| `401` | Missing, invalid or revoked key (`auth.required`, `auth.invalid_api_key`) | `SheetsAuthError` |
| `403` | Agent policy (`policy.write_denied`, `policy.proposal_denied`, `policy.share_denied`), admin- or human-only endpoint (`auth.forbidden`, `auth.human_required`), not the author (`proposal.not_author`) | `SheetsPolicyDeniedError` (subclass of `SheetsAuthError`) |
| `404` | Not found (`workbook.not_found`, `table.not_found`, `row.not_found`, `column.not_found`, `proposal.not_found`, …). A trashed workbook reads as 404 unless `include_trashed`. | `SheetsNotFoundError` |
| `405` | Wrong HTTP method (`request.method_not_allowed`) | `SheetsApiError` |
| `409` | **Optimistic lock** (`row.version_conflict`, `workbook.version_conflict`, `proposal.stale`) raises `SheetsVersionConflictError`. Other conflicts (`*.slug_exists`, `workbook.trashed`, `workbook.not_trashed`, `lease.held`, `lease.not_held`, `column.incompatible_values`, `proposal.not_pending`, `proposal.undo_expired`, `api_key.already_revoked`, `conflict.duplicate`) raise `SheetsApiError`. | see left |
| `413` | CSV over 10,000 data rows (`csv.too_many_rows`) or 32 MiB, or a companion message over its size cap | `SheetsApiError` |
| `422` | `formula.read_only`: a cell write or proposal targeted a formula column. `details` has `column_id` and `column_slug`. | `SheetsFormulaReadOnlyError` |
| `429` | Rate limited: `rate_limit.exceeded` (share / export / import / preview, with a `Retry-After` header and `details.retry_after`), `proposal.rate_limited` (the agent's `max_proposals_per_hour`), `companion.rate_limited` | `SheetsRateLimitError` (`.retry_after`) |
| `503` | `companion.disabled` on the bridge while the companion is off, or `health.php` with a broken DB | `SheetsApiError` |
| `5xx` | `server.error` (never leaks internals) | `SheetsApiError` |

### Optimistic locking (409)

There are two locks.

- **Row lock** (`sheet_rows.version`): `update-row.php` and `delete-row.php` **require** the row `expected_version`. Each `batch-update-rows.php` update and each `delete-rows.php` entry carries its own. A row write bumps the row version only; the workbook keeps its version.
- **Workbook lock** (`workbooks.version`): structural writes (`update-workbook`, `create-`/`update-`/`delete-table`, `create-`/`update-`/`delete-column`, `restore-workbook-revision`, and `import-csv` in `table` / `append` mode) **require** the workbook `expected_version`. `delete-workbook` and `snapshot-workbook` enforce it when given. Each structural write bumps the workbook version and cuts a revision.

A mismatch never overwrites. It answers with the live copy:

```json
{"success": false, "error": "Row has been changed since you loaded it.",
 "error_object": {"code": "row.version_conflict", "message": "…",
                  "details": {"expected_version": 3, "current_version": 5}},
 "row": {"id": 41, "table_id": 7, "version": 5, "cells": {"12": "…"}},
 "current_version": 5}
```

- `workbook.version_conflict` carries `workbook`, the live structure with its tables and columns.
- `proposal.stale` carries `current_version` and the live `row` (on accept, also `proposal` and `stale_reasons`).
- A multi-row `delete-rows.php` conflict lists the stale `rows` and deletes nothing.
- `batch-update-rows.php` does **not** fail on stale rows. It skips them and returns them in `conflicts` (`[{row_id, expected_version, row}]`).

The SDK raises `SheetsVersionConflictError` with `.live_row`, `.live_workbook`, `.current_version`, `.expected_version` and `.conflicts`. Re-read, merge, then retry with the new version. As an agent, you can instead submit a proposal with the new `base_version`. **A lease never blocks a correct save.**

## Python SDK

```python
from sheets_sdk import SheetsClient, SheetsVersionConflictError, row_filter

sheets = SheetsClient("http://127.0.0.1:8080", api_key="sht_…")
wb = sheets.create_workbook("Pipeline")["workbook"]
t = sheets.create_table(wb["id"], "Deals", expected_version=wb["version"])
table, v = t["table"], t["workbook"]["version"]
v = sheets.create_column(table["id"], "Amount", v, col_type="number")["workbook"]["version"]
row = sheets.create_row(table["id"], {"amount": "1200"})["row"]
try:
    sheets.update_row(row["id"], row["version"], {"amount": "1300"})
except SheetsVersionConflictError as e:
    print(e.live_row["version"])
big = sheets.list_rows(table["id"], sort="-amount", filters=[row_filter("amount", "gt", 1000)])
csv = sheets.export_csv(table["id"]).text
```

It uses the standard library only (`urllib`). Install from the repo root with `pip install -e .` (dev: `pip install -e '.[dev]'`). `export_csv()` returns a `Download(content, content_type, filename)`. `SheetsClient.companion(token)` returns a `CompanionBridgeClient`.

## Endpoints

The "Policy" column shows what an **agent** account needs. Humans are never restricted by policy; see [agent-policies.md](agent-policies.md).

- **R** = any level, including `read_only`.
- **P** = `propose` or above.
- **F** = `full_manage`, resolved for that workbook (per-workbook override first, then the global row).
- **Admin** = human admin only.
- **Human** = any human account.

### Health & identity

| Endpoint | Method | Params | Policy / auth | SDK |
|---|---|---|---|---|
| `health.php` | GET | — | none | `health()` |
| `session-login.php` | POST | `username` (or `email`), `password` → `{user, csrf_token}` and sets the cookie | none (browser) | — |
| `session-logout.php` | POST | — (CSRF) | session | — |
| `session-me.php` | GET | — → `{user, csrf_token}` | session only | — |

The three `session-*` endpoints serve the browser UI. The SDK authenticates with API keys only.

### Users, API keys, audit

| Endpoint | Method | Params | Auth | SDK |
|---|---|---|---|---|
| `list-users.php` | GET | `account_type` (`human`\|`agent`), `include_disabled` | Admin | `list_users()` |
| `create-user.php` | POST | `username`, `email`, `password`, `role`, `account_type`, `display_name` → `201 {user}`. A new agent is seeded with `propose` and 20 proposals/hour. | Admin (`409 user.exists`) | `create_user()` |
| `update-user.php` | POST | `user_id` (default: self), `display_name`, `timezone`, `skin_slug`. Admin only: `email`, `role`, `status`, `must_change_password`, `password`. | self or Admin (`400 validation.self_lockout`) | `update_user()` |
| `create-api-key.php` | POST | `name` (≤100), `user_id`, `scopes[]` → `201`. The plaintext is at `api_key.api_key` and is **shown once**. | a human for themselves; Admin for anyone (agents cannot mint their own) | `create_api_key()` |
| `list-api-keys.php` | GET | `user_id`, `all` (admin). Hidden `companion_bridge` keys are never listed. | self or Admin | `list_api_keys()` |
| `revoke-api-key.php` | POST | `key_id` (alias `id`) | owner or Admin (`409 api_key.already_revoked`) | `revoke_api_key()` |
| `list-audit-logs.php` | GET | `actor_user_id`, `action`, `entity_type`, `entity_id`, `limit`, `offset` | Admin | `list_audit_logs()` |

### Workbooks

| Endpoint | Method | Params | Policy | SDK |
|---|---|---|---|---|
| `list-workbooks.php` | GET | `include_trashed`, `trashed_only`, `limit` (≤500, default 100), `offset` → `{workbooks}` with share state | R | `list_workbooks()` |
| `get-workbook.php` | GET | `id` (alias `workbook_id`), `include_rows`, `include_trashed` → `{workbook, tables}` (tables carry `columns`, and `rows` with `include_rows`) | R | `get_workbook()`, `get_table()` |
| `create-workbook.php` | POST | `title`, `slug`, `change_summary` → `201 {workbook}`, an **empty** workbook at version 1. A derived slug gets `-2`, `-3`, …; an explicit slug collision is `409 workbook.slug_exists`. | F (global) | `create_workbook()` |
| `update-workbook.php` | POST | `id`, **`expected_version`**, `title`, `slug`, `change_summary` | F | `update_workbook()` |
| `delete-workbook.php` | POST | `id`, optional `expected_version` → moves it to the **trash** | F | `delete_workbook()` |
| `restore-workbook.php` | POST | `id` (`409 workbook.not_trashed`). A taken slug restores as `{slug}-2`, … | F | `restore_workbook()` |
| `snapshot-workbook.php` | POST | `workbook_id`, `change_summary`, optional `expected_version` → `201 {workbook, revision}` ("name this version") | F | `snapshot_workbook()` |
| `end-edit-session.php` | POST | `workbook_id` → `{revision (or null), workbook}`. Cuts "Edited {n} cells in {table}" when row writes exist since the latest revision, and releases the caller's lease. | F | `end_edit_session()` |

### Revisions

Every structural write cuts a revision holding a full snapshot. Row writes are folded into revisions by `end-edit-session`, by "Before {operation}" revisions ahead of risky changes (column delete, type or formula change, table delete, restore, multi-row delete, large paste / clear), and by proposal accepts. History only moves forward.

| Endpoint | Method | Params | Policy | SDK |
|---|---|---|---|---|
| `list-workbook-revisions.php` | GET | `workbook_id` (alias `id`), `limit` (default 50), `offset` | R | `list_revisions()` |
| `get-workbook-revision.php` | GET | `workbook_id`, `version` → `{revision}` with its snapshot | R | `get_revision()` |
| `restore-workbook-revision.php` | POST | `workbook_id`, `version`, **`expected_version`** → `{workbook, revision}`. Writes a **new** version. Surviving rows get `version + 1`, so stale row writers get a 409. | F | `restore_revision()` |

### Soft edit lease

A lease marks "someone is editing" for 5 minutes (`SHEETS_LEASE_TTL_SECONDS = 300`). It is a courtesy only: it never blocks a row or structural write that carries the right version.

| Endpoint | Method | Params | Notes | SDK |
|---|---|---|---|---|
| `acquire-workbook-lease.php` | POST | `id`, `force` | F. Returns `409 lease.held` (holder in `lease`) unless `force`. | `acquire_lease()` |
| `renew-workbook-lease.php` | POST | `id` | F. Returns `409 lease.not_held` if you hold no active lease. | `renew_lease()` |
| `release-workbook-lease.php` | POST | `id` | Idempotent. Only the holder (or a human admin) may release an active lease. | `release_lease()` |

All three answer `{workbook, lease}`, where `lease = {active, locked_by, lock_expires_at, …}`.

### Tables

| Endpoint | Method | Params | Policy | SDK |
|---|---|---|---|---|
| `list-tables.php` | GET | `workbook_id` (alias `id`) → `{tables}` with `column_count`, `row_count` | R | `list_tables()` |
| `create-table.php` | POST | `workbook_id`, `name`, `slug`, **`expected_version`** → `201 {table, workbook}` | F | `create_table()` |
| `update-table.php` | POST | `id` (alias `table_id`), **`expected_version`**, `name`, `slug`, `sort_order` (`409 table.slug_exists`) | F | `update_table()` |
| `delete-table.php` | POST | `id`, **`expected_version`** → `{deleted, table, workbook}`. Deletes the table with its columns, rows and cells. | F | `delete_table()` |

There is no single-table GET. `get_table(workbook_id, table_id)` in the SDK reads it from `get-workbook.php`.

### Columns & formulas

| Endpoint | Method | Params | Policy | SDK |
|---|---|---|---|---|
| `list-columns.php` | GET | `table_id` (alias `id`) | R | `list_columns()` |
| `create-column.php` | POST | `table_id`, `name`, `slug`, `col_type` (`text`\|`number`\|`date`\|`checkbox`\|`single_select`, default `text`), `options[]` (select only), `footer` (`sum`\|`count`\|`average`\|`min`\|`max`), `formula`, **`expected_version`** → `201 {column, workbook}`. Existing rows are backfilled. | F | `create_column()` |
| `update-column.php` | POST | `id` (alias `column_id`), **`expected_version`**, `name`, `slug`, `col_type`, `options`, `footer`, `formula` (`null`/`""` turns a formula column into plain values), `sort_order`, `clear_invalid` → `{column, workbook, cleared_cells}`. Incompatible values are `409 column.incompatible_values` unless `clear_invalid`. | F | `update_column()` |
| `delete-column.php` | POST | `id`, **`expected_version`**. Formulas that referenced the column recompute to empty. | F | `delete_column()` |
| `validate-formula.php` | POST | `table_id`, `formula`, `column_id` (the column being edited), `name`, `col_type` → `{valid: true, formula, display, references}` or `{valid: false, error: {code, message, reason}}`. It is a dry run and never writes. | R | `validate_formula()` |

**Formulas** are column formulas, not cell formulas. One formula per column is evaluated server-side for every row and **stored** as that row's cell value, so search, CSV, shares, proposals and agents all read plain values. A formula starts with `=` and refers to other columns of the **same row** as `[Column name]`. References are stored id-keyed (`= [#12] * [#13]`) and displayed by name, so renaming a column never breaks a formula. There are **no A1 addresses inside formulas** (`= C7 * 2` is rejected: "Cell addresses like C7 can't be used in formulas — use [Column name]."), and no ranges or cross-row references. The ten functions are `SUM`, `MIN`, `MAX`, `AVERAGE`, `COUNT`, `ROUND`, `IF`, `AND`, `OR` and `CONCAT`. Formulas are limited to 2,000 characters. Formula cells are read-only to every write path (`422 formula.read_only`). Evaluation errors store an empty value; `grid-rows.php` reports the messages at read time. The full language is VISUAL-SPEC §6.

### Rows

| Endpoint | Method | Params | Policy | SDK |
|---|---|---|---|---|
| `list-rows.php` | GET | `table_id` (alias `id`), `limit` (≤1000, default 200), `offset`, `sort`, repeated `f` → `{rows}` + `meta.{count,total,matched,limit,offset,sort,filters}` | R | `list_rows()` |
| `get-row.php` | GET | `id` (alias `row_id`) → `{row}` (`id`, `table_id`, `version`, `cells`) | R | `get_row()` |
| `create-row.php` | POST | `table_id`, `cells` (optional) → `201 {row}` at version 1. The workbook version is unchanged. | F | `create_row()` |
| `update-row.php` | POST | `id`, **`expected_version`** (row), `cells` (non-empty) → `{row}` | F | `update_row()` |
| `delete-row.php` | POST | `id`, **`expected_version`** (row) → `{deleted, row}` | F | `delete_row()` |
| `batch-update-rows.php` | POST | `table_id`, `operation` (`edit`\|`paste`\|`cut`\|`clear`\|`undo`\|`redo`), `updates: [{row_id, expected_version, cells}]`, `creates: [{cells}]` (paste only) → `{rows, created, conflicts, errors, changed_cells, revision_before, workbook}`. One transaction, at most 1,000 rows (`400 paste.too_many_rows`). A bad value or a formula target fails the whole batch. A paste / cut / clear changing more than 20 existing cells cuts a "Before …" revision first. | F | `batch_update_rows()` |
| `delete-rows.php` | POST | `table_id`, `rows: [{row_id, expected_version}]`, `dry_run` → `{deleted, pending_proposals, rows, revision_before, workbook, dry_run}`. All-or-nothing. More than one row cuts "Before deleting {n} rows from {table}". | F | `delete_rows()` |
| `grid-rows.php` | GET | `table_id`, either the list-rows params or `row_id=1,2,…`, plus `locate` (that row's position in this view), `count_column` (value counts) → `{rows, errors}` + `meta` | R | `grid_rows()` |
| `table-footer.php` | GET | `table_id`, repeated `f` → `{footers}` + `meta.{matched,total,filters}`. Aggregates cover every matching row. | R | `table_footer()` |

**Personal view** (list-rows, grid-rows, table-footer, export-csv `view=shown`). This is per request and **never persisted**: it never bumps a version or writes to the workbook.

- `sort=<slug|column_id>` sorts ascending; `sort=-<slug>` sorts descending. One key only.
- `f=<slug>:<op>[:<value>]` is one condition per column. Repeated `f=` parameters are ANDed (`f[]=` also works).
- Ops by type:
  - text: `contains`
  - number: `eq` `ne` `lt` `gt` `empty`
  - date: `before` `after` `between:<d1>,<d2>` `empty`
  - checkbox: `checked` `unchecked`
  - single_select: `any:<label>,<label>` (a comma inside a label is `\,`)
- Bad input is `400 validation.invalid_sort` / `validation.invalid_filter`.
- Example: `list-rows.php?table_id=7&sort=-close&f=status:any:Won,Lost&f=amount:gt:1000`. In the SDK: `list_rows(7, sort="-close", filters=["status:any:Won,Lost", "amount:gt:1000"])`, or build conditions with `row_filter()`.

### Search

| Endpoint | Method | Params | Policy | SDK |
|---|---|---|---|---|
| `search.php` | GET | `q`, `workbook_id`, `limit` (1–100, default 20, per group), `offset` → `{workbooks, rows}` + `meta.{query,workbook_id,count,total_workbooks,total_rows,limit,offset}` | R | `search()` |

SQLite FTS5 (`sheets_fts`, bm25) searches workbook titles and row values of **live** workbooks.

### CSV import / export

| Endpoint | Method | Params | Policy | SDK |
|---|---|---|---|---|
| `preview-csv.php` | POST | A source: JSON `csv` (text), JSON `csv_base64` (binary-safe bytes), or multipart `file`. Options: `filename`, `delimiter` (`,` `;` `tab`), `encoding` (`utf-8`\|`utf-8-bom`\|`windows-1252`, detected when omitted), `first_row_is_column_names`, `date_order` (`mdy`\|`dmy`, required when dates read both ways), `columns: [{index, name, type, skip}]` → `{preview}`. Read-only: detection, mapping, the first 20 rows and issue counts. 60/hour. | any authed | `preview_csv()` |
| `import-csv.php` | POST | Same source and options, plus `mode`: `workbook` (+ `title`), `table` (+ `workbook_id`, `table_name`), or `append` (+ `table_id`). `table` and `append` need the workbook **`expected_version`**. → `201` (`200` for append) `{workbook, table, columns, mode, imported_rows, blank_values, …}`. Over 10,000 rows is `413 csv.too_many_rows` (refused whole). Every mode except `workbook` cuts "Before import of {file}" first and runs in one transaction. 20/hour. | F (global for `workbook`) | `import_csv()` |
| `export-csv.php` | GET | `table_id`, `view` (`all` default \| `shown`), with `shown`: `sort`, repeated `f`, `hide=slug,…` → **`text/csv`** attachment. 30/hour. | R | `export_csv()` → `Download` |

In the SDK, `csv="…"` (str) is sent as `csv`, `csv=b"…"` (bytes) as `csv_base64`, and `file=path` as a multipart upload.

### Proposals (inbox)

An agent without canonical write access **proposes** cell values, and a human accepts or rejects them. One proposal per request: there is deliberately no bulk accept or reject (`400` on array ids). Statuses: `pending` → `accepted` | `rejected` | `withdrawn`.

| Endpoint | Method | Params | Who | SDK |
|---|---|---|---|---|
| `create-proposal.php` | POST | `proposal_type` (`cell_patch`\|`row_patch`), `workbook_id` (alias `wb`), `table_id`, `row_id` (required for `cell_patch`; omit on `row_patch` for a **new row**), `base_version` (the row version you read), `cells` (alias `patch`), `rationale` (≤2000) → `201 {proposal}` | P (`403 policy.proposal_denied` for `read_only`, `429 proposal.rate_limited`, `409 proposal.stale`, `422 formula.read_only`) | `create_proposal()` |
| `list-proposals.php` | GET | `workbook_id` (alias `wb`), `status`, `created_by_user_id`, `limit` (≤200, default 50), `offset`. Each proposal carries `stale` / `stale_reasons`. Trashed workbooks are hidden. | any authed | `list_proposals()` |
| `get-proposal.php` | GET | `id` (alias `proposal_id`) | any authed | `get_proposal()` |
| `accept-proposal.php` | POST | `id`. **Edit & Accept:** `cells` + `expected_version` (the live row version) → `{proposal, row, workbook, revision}` | Human (`403 auth.human_required`) | `accept_proposal()` |
| `reject-proposal.php` | POST | `id`, `review_note` | Human | `reject_proposal()` |
| `undo-reject-proposal.php` | POST | `id`: your own rejection, within 15 minutes (`409 proposal.undo_expired`, `proposal.not_rejected_by_you`) | Human | `undo_reject_proposal()` |
| `withdraw-proposal.php` | POST | `id` | the author, while pending (`403 proposal.not_author`) | `withdraw_proposal()` |

A plain accept rechecks staleness. The row version may have moved, or a target column may have been deleted, retyped, or turned into a formula; either case is `409 proposal.stale`. Edit & Accept skips the `base_version` guard but enforces the row lock (`409 row.version_conflict`). An accept writes as the accepting human, bumps the workbook version, and cuts an "Accepted {author}'s proposal" revision. Other conflicts: `409 proposal.not_pending`, `409 workbook.trashed`.

### Agent policies (admin)

| Endpoint | Method | Params | SDK |
|---|---|---|---|
| `list-agent-policies.php` | GET | `agent_user_id` → `{policies}` | `list_agent_policies()` |
| `get-agent-policy.php` | GET | `agent_user_id`, `workbook_id` → `{policy (row or null), effective_level, effective_max_proposals_per_hour, effective_allow_public_share}` | `get_agent_policy()` |
| `set-agent-policy.php` | POST | `agent_user_id`, `level` (`read_only`\|`propose`\|`full_manage`), `workbook_id` (override), `max_proposals_per_hour` (1–1000), `allow_public_share` → `{policy}`. Idempotent upsert, audit-logged. | `set_agent_policy()` |

All of these are **Admin** only. A non-agent account is `400 validation.not_agent`. See [agent-policies.md](agent-policies.md).

### Outbox & webhooks

Workbook and proposal changes write `outbox_events` in the same transaction as the change. Event types: `workbook.created`, `workbook.updated`, `workbook.trashed`, `workbook.restored`, `proposal.submitted`, `proposal.accepted`, `proposal.rejected`, `proposal.withdrawn`. Payloads carry ids, versions, the title and the actor, never cell contents.

| Endpoint | Method | Params | Who | SDK |
|---|---|---|---|---|
| `list-outbox.php` | GET | `since_id` (exclusive), `event_type`, `unacked`, `limit` (1–200, default 50) → `{events}` + `meta.{count,last_id}`, oldest first | any authed | `list_outbox()` |
| `ack-outbox.php` | POST | `event_id` (alias `id`). One event per request; idempotent. | any authed | `ack_outbox()` |
| `list-webhooks.php` | GET | — | Admin | `list_webhooks()` |
| `create-webhook.php` | POST | `url`, `events[]` (empty = `*`), `name`, `is_active` → `201`. The signing `secret` is returned **once**. | Admin | `create_webhook()` |
| `update-webhook.php` | POST | `id` (alias `webhook_id`), `url`, `events`, `name`, `is_active` | Admin | `update_webhook()` |
| `delete-webhook.php` | POST | `id` → `{deleted, id}` | Admin | `delete_webhook()` |

`php tools/dispatch-outbox.php` delivers webhooks. Each POST carries `X-Sheets-Event`, `X-Sheets-Timestamp` and `X-Sheets-Signature: sha256=<hex>`, the HMAC-SHA256 of the raw JSON body with the webhook secret.

### Sharing

Each workbook has at most one share token.

| Endpoint | Method | Params | Policy | SDK |
|---|---|---|---|---|
| `share-workbook.php` | POST | `workbook_id`, `expires_in_hours` (1–8760) or `expires_at`. With neither, the link never expires. Calling again **rotates** the token. 60/hour. `409 workbook.trashed`. | human, or an agent above `read_only` **and** with `allow_public_share` (`403 policy.share_denied`) | `share_workbook()` |
| `revoke-share.php` | POST | `workbook_id` | same as share | `revoke_share()` |
| `get-share.php` | GET | `workbook_id` (alias `id`) | any authed | `get_share()` |
| `list-shares.php` | GET | — | any authed | `list_shares()` |

The public page is `/share.php?token=…[&t={table_slug}][&format=csv]`. It is neutral, read-only and unauthenticated, shows up to 1,000 rows per table, and its CSV is byte-identical to `export-csv.php` `view=all`. Unknown, expired, turned-off and trashed tokens all get the same 404. It is rate-limited per IP (120 / minute).

## Companion bridge

The companion bridge is `/companion-bridge/api/v1/*.php`, a pull bridge for a companion agent. It ships **off**: until `SHEETS_COMPANION_ENABLED=1`, every route except `health.php` answers `503 companion.disabled`. The server never makes an outbound call and never calls an LLM; the companion *polls*. The client is `CompanionBridgeClient` (or `SheetsClient.companion(token)`). Auth is always `Authorization: Bearer <token>`.

| Endpoint | Method | Params | Bearer token | SDK |
|---|---|---|---|---|
| `health.php` | GET | — → `{status, app, enabled, db_ok, time_utc}` (`503` when the bridge DB is down) | none | `health()` |
| `poll.php` | GET | `since_id`, `limit` (≤100, default 20) → `{messages, next_since_id}`. Messages are un-acked inbound items, oldest first, at least once. Each carries `message_id`, `thread_id`, `user_id`, `username`, `timezone`, `body`, `context`, `workbook_title`, `created_at`, and the user's hidden bridge `api_key`. | poller | `poll()` |
| `ack.php` | POST | `ids[]` (alias `message_ids`, 1–500) → `{acked}` | poller | `ack()` |
| `reply.php` | POST | `thread_id`, `body` (≤64 KiB), `in_reply_to_id`, `metadata` → `201 {message}`. `metadata.proposal_id` shows "± Cells sent to Proposals → Review". | poller | `reply()` |
| `threads.php` | GET / POST | POST: `title` → `201 {thread}` | human's bridge token (or session + CSRF) | `list_threads()`, `create_thread()` |
| `messages.php` | GET / POST | GET: `thread_id`, `after_id`, `limit`. POST: `body` (≤16 KiB, `413`), `thread_id`, `context` → `201`. 30 messages / minute / user (`429`). | human's bridge token (or session + CSRF) | `list_messages()`, `send_message()` |

- **Poller tokens:** `SHEETS_COMPANION_POLL_KEY` (default empty, which keeps the poll path closed with `401`), or an **agent** account's own `companion_bridge` key. A standard API key is `403`.
- **User tokens:** a human's hidden `companion_bridge` key. It is never shown in HTML, session JSON or `list-api-keys.php`, and is only handed to the poller. It is **refused on `/api/*` (403)**, so the companion changes data only under its own agent account and policy (default `propose`), usually as a proposal.
- **Context:** exactly eight keys: `page`, `workbook_id`, `workbook_version`, `table_id`, `row_id`, `column_id`, `filter_active`, `focused_proposal_id`. Anything else is dropped. The server re-validates every id against the DB (live workbook, ids that belong to it), and `workbook_version` always comes from the DB. Cell content, A1 addresses, column names and filter values never travel.

## Browser routes (not API)

`/` and `/admin/*.php` are the human UI: home, workbook grid, import, export, history, proposals, agents, settings, companion and login. `/share.php` is the public share page. None of these are part of the SDK surface.

---

Docs license: CC BY-SA 4.0 ([LICENSE-DOCS](../LICENSE-DOCS)).
