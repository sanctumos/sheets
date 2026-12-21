# Architecture

Sanctum Sheets is a framework-free **PHP 8.3 + SQLite (WAL, FTS5)** application. It provides:

- workbooks of typed tables (columns, rows, cells)
- column formulas and footer aggregates
- a personal sort/filter view
- revision history with optimistic row and workbook locks, plus soft edit leases
- an agent proposals inbox and a transactional outbox with webhooks
- CSV import/export and public share pages
- an optional companion pull bridge

It has the same shape as the other Sanctum Productivity Suite apps (Docs, Notes, Calendar). This file is the operator view of what shipped. [`ARCHITECTURE.md`](ARCHITECTURE.md) is the original build plan (Tasks Doc #2074), and [`VISUAL-SPEC.md`](VISUAL-SPEC.md) is the locked visual and behavioural contract; that spec wins wherever the two differ.

## Layout

```
public/                       web root (`php -S 127.0.0.1:8080 -t public` for dev; no .htaccess / nginx rules)
  index.php                   entry → /admin/login.php or /admin/index.php
  share.php                   public read-only share page (neutral share.css, never the admin skin)
  api/*.php                   one flat endpoint per file - see api.md
  companion-bridge/api/v1/    pull bridge: health, poll, ack, reply, threads, messages
  admin/*.php                 human UI: index (home), workbook (grid), import, export, history, proposals,
                              agents, settings, companion, login, logout
  includes/*.php              all logic (no framework, no autoloader)
  assets/{css,js,skins,fonts,vendor}, share.css   self-hosted CSS/JS/fonts (Bootstrap, companion shell)
db/                           sheets.db (+ -wal/-shm), companion_bridge.db - git-ignored
tools/                        bootstrap-admin.php, dispatch-outbox.php, contrast-check.php,
                              migrations/*.sql, design-smoke/ (visual smokes)
tests/php/                    PHPUnit (Unit, Integration)
sheets_sdk/  smcp_plugin/sheets/   Python client and SMCP plugin (stdlib only)
tests/python/                 pytest (mocked transport + live `php -S` roundtrip)
```

Every endpoint file does the same four things:

1. send the security headers
2. require a method
3. authenticate (`sheetsRequireApiAuth`), plus a policy check where needed (`sheetsRequireCanonicalWrite`, `sheetsRequireAdmin`)
4. call an `includes/` function and wrap the result in the standard envelope (`sheetsApiSuccess` / `sheetsApiError`)

Domain exceptions map to statuses in one place (`sheetsApiHandleException` in `domain.php`):

| Exception | Status |
|---|---|
| `SheetsValidationException` | 400, or 422 / 413 where set |
| `SheetsForbiddenException` | 403 |
| `SheetsNotFoundException` | 404 |
| `SheetsConflictException` | 409, with the live snapshot merged into the body |
| `SheetsRateLimitedException` | 429 |

Anything else is a generic `500 server.error` that never leaks internals.

### Includes at a glance

| File | Responsibility |
|---|---|
| `config.php`, `database.php` | env-driven constants (`SHEETS_DB_PATH`, `SHEETS_COMPANION_*`, `SHEETS_SESSION_NAME`); PDO/SQLite with WAL, foreign keys, busy timeout and idempotent migrations |
| `auth.php`, `api_auth.php`, `csrf.php`, `audit.php` | users, sessions, API keys (`sht_` + 48 hex, stored as SHA-256), envelope helpers, CSRF for session writes, audit log |
| `domain.php` | exceptions, id/bool/version input helpers, slugs, transactions |
| `workbooks.php`, `tables.php` | workbook CRUD, trash, leases; tables, columns, rows and cells under the two locks |
| `formula.php` | the formula parser, validator, evaluator and footer aggregates |
| `query.php`, `grid.php` | personal sort/filter (`sort=`, repeated `f=`); the grid window, batch writes, multi-row delete |
| `revisions.php`, `history.php` | snapshots, restores, "Before …" revisions, end-edit-session; the history compare UI |
| `search.php` | FTS5 query building, bm25 ranking, row/workbook hits |
| `csv.php` | CSV decode/detect/preview/import/export (BOM, CRLF, RFC 4180, injection guard) |
| `agent_policies.php`, `proposals.php`, `proposals_ui.php` | policy resolution; proposal workflow; inbox UI |
| `outbox.php`, `rate_limit.php` | transactional outbox + webhooks + dispatcher; per-user/IP buckets |
| `sharing.php`, `share_page.php` | share tokens; the public page |
| `companion_bridge.php` | the pull bridge (separate SQLite file) |
| `skin.php`, `layout.php`, `security_headers.php` | skins, shell chrome, headers |

## Data model (SQLite)

The data lives in a single file, `db/sheets.db`. The schema is in `tools/migrations/001_initial.sql` (plus `002_agent_policy_defaults.sql`):

- `users`
- `api_keys` (`key_kind` = `standard` | `companion_bridge`)
- `workbooks` (`version`, `trashed_at`, lease columns, `share_token` / `share_expires_at`)
- `sheet_tables`
- `sheet_columns` (`col_type`, `options_json`, `footer`, `formula`)
- `sheet_rows` (`version`, `sort_order`)
- `sheet_cells` (`value_text`, one per row × column)
- `sheet_revisions` (full snapshots)
- `sheets_fts` (FTS5)
- `agent_policies`
- `proposals`
- `outbox_events`
- `webhooks`
- `audit_logs`
- `app_settings`

Bookkeeping tables (`outbox_dispatch`, `rate_limits`) are created lazily and idempotently. The companion bridge keeps its own file (`SHEETS_COMPANION_DB_PATH`, default `db/companion_bridge.db`).

Cell values are stored as text and type-checked on write. A formula column's results are stored like any other cell, so every reader (search, CSV, shares, proposals, agents, the companion) sees plain values.

## Versions and optimistic locking

There are two independent locks.

- **Row lock.** `sheet_rows.version` starts at 1 and increments on every row write. `update-row` is `UPDATE … WHERE id = ? AND version = ?`, with the version bump as the first statement so SQLite takes the write lock before anything is read. A mismatch throws `409 row.version_conflict` carrying the live row instead of overwriting. Row writes touch the workbook's `updated_at` but **not** its version, so two people editing different rows never conflict.
- **Workbook lock.** `workbooks.version` guards structure: the title, tables, columns, restores and table/append imports. A mismatch is `409 workbook.version_conflict` carrying the live structure. Every structural write cuts a `sheet_revisions` row with a full snapshot.

Row edits are folded into history by `end-edit-session` ("Edited {n} cells in {table}", after 5 minutes idle or on `pagehide`). Risky operations are preceded by "Before {operation}" revisions (`sheetsCutBeforeRisky`): column delete, type/formula/option changes, table delete, restore, multi-row delete, and pastes or clears over 20 cells. Proposal accepts cut "Accepted {author}'s proposal". Restoring a revision writes a **new** version, so history only moves forward. Surviving rows get `version + 1`, so a client holding a pre-restore row version gets a 409, never a silent overwrite. Trashing is soft (`trashed_at`). Permanent delete exists only in the admin UI, from the trash.

## Leases

A lease is two columns on the workbook row (`locked_by`, `lock_expires_at`) with a TTL of 300 seconds.

- `acquire` fails with `409 lease.held` while another user's lease is active, unless `force`.
- `renew` extends the caller's own lease.
- `release` is idempotent. The holder or a human admin may release.

The grid takes the lease silently. It is a **courtesy only**: no write is ever refused because of a lease, only because of a stale version.

## Formulas

The v1 formula model is VISUAL-SPEC §6, implemented in `formula.php`.

- **Column formulas, not cell formulas.** A column may carry one formula. It is evaluated server-side once per row, and the result is stored as that row's cell value.
- **No A1 inside formulas.** A formula refers only to other columns of the same row, as `[Column name]`. References are stored id-keyed (`= [#12] * [#13]`) and displayed by name, so renaming a column never breaks a formula. There are no A1 references, ranges, cross-row or cross-table references, volatile functions or user-defined functions. A1 addresses (name box, column letters, row numbers) exist only for navigation in the grid.
- **Syntax.**
  - A formula starts with `=`.
  - Operators: `+ - * /`, `&` (join text), and the comparisons `= <> < > <= >=` (non-associative).
  - Literals: numbers, `"text"`, `TRUE` / `FALSE`.
  - Exactly ten functions: `SUM`, `MIN`, `MAX`, `AVERAGE`, `COUNT`, `ROUND`, `IF`, `AND`, `OR`, `CONCAT`.
  - At most 2,000 characters.
- **Result type** is the column's `col_type` (`number` by default; also `text`, `date` or `checkbox`, never `single_select`).
- **Writes.** Formulas are validated on save (`validate-formula.php` is the dry run) and recomputed when an input cell, the formula, or a column type changes. A formula cell is read-only to every write path (`422 formula.read_only`), proposals included. Evaluation errors store an empty value; `grid-rows.php` reports the message at read time.
- **Footer aggregates.** Each column may also have one footer (`sum`, `count`, `average`, `min`, `max`). `table-footer.php` computes it over the rows matching the caller's personal filter.

## Personal view and search

Sort and filter are **personal and never persisted** (`query.php`): `sort=[-]slug` plus repeated `f=slug:op:value`, applied in SQL over the whole table. `meta.total` and `meta.matched` give the counts. The browser keeps the view in the URL and in `localStorage`; it is never written to the workbook. `sheets_fts` indexes workbook titles and row values of **live** workbooks and is synced inside the write transaction. `search.php` ranks with bm25, and `health.php` reports `fts5_ok`.

## Proposals, outbox & webhooks

Agents below `full_manage` write nothing canonical. They insert `proposals` rows (`cell_patch` / `row_patch`, keyed to a row `base_version`). A human accepts, edits and accepts, or rejects each one, one at a time; accepts go through the normal row-locked write path. Workbook and proposal changes emit `outbox_events` in the same transaction. Consumers poll (`list-outbox` / `ack-outbox`). Webhooks are an optional push layer run by `php tools/dispatch-outbox.php`, signed with HMAC-SHA256 `X-Sheets-Signature` and retried with backoff (up to 6 attempts). Policy details are in [agent-policies.md](agent-policies.md).

## Skins and the admin shell

Every `/admin/*` page renders through `layout.php`. Each human picks a **skin** in Settings. It resolves as follows (`skin.php`):

1. `?preview_skin=` (admins only, never saved)
2. `users.skin_slug`
3. `app_settings.default_skin_slug`
4. `hey`

The catalog is `hey` (default), `ledger`, `brutalist` and `obsidian`. Skins are CSS-only (`assets/skins/<slug>.css`) and drive the `--sheet-*` tokens. The component CSS (`assets/css/sheets.css`) uses only those tokens, and fonts are self-hosted with only the active skin's fonts loaded. `php tools/contrast-check.php` recomputes the VISUAL-SPEC contrast tables and fails below target. The public share page never uses an admin skin: it uses neutral `share.css` with a contrast-checked accent. The grid on `/admin/workbook.php` is **always editable** (no Edit button), a named exception to Docs' read-first View.

## Companion bridge

The companion is a configurable **pull** bridge. It ships **off**: `SHEETS_COMPANION_ENABLED` defaults to false. While it is off:

- there is no chat bubble
- the drawer's third tab reads "Companion is off"
- `/admin/companion.php` 404s
- every bridge route except `health` answers `503`

When it is on, the flow works like this:

- **Humans** chat through `threads.php` / `messages.php` (session + CSRF, or their hidden companion token). Each message carries exactly the eight page-context keys (`page`, `workbook_id`, `workbook_version`, `table_id`, `row_id`, `column_id`, `filter_active`, `focused_proposal_id`). The server re-validates every id against the DB and never accepts cell content.
- **The companion agent** polls (`poll.php`), acks and replies using `SHEETS_COMPANION_POLL_KEY` or its own `companion_bridge` key. The bridge **never makes an outbound call and never calls an LLM**, so there is no callback secret or inbound firewall hole to manage.
- **Hidden tokens.** A human's hidden token is AES-256-GCM encrypted in the bridge DB, only SHA-256 in `api_keys`, and handed only to the poller. It is refused on `/api/*`. The companion therefore changes data only under its own agent account and policy (default `propose`, so it files proposals).
- **Limits.** State lives in the bridge's own SQLite file. User messages are rate-limited (30 / minute) and size-capped (16 KiB in, 64 KiB out).
- **Display name.** It comes from `SHEETS_COMPANION_NAME` (default `Companion`) and is never hard-coded in markup, CSS or JS.

## Security notes

- API keys are accepted only via `X-API-Key` / `Authorization: Bearer`; query-string keys are rejected. Keys are stored hashed, and the plaintext is shown once at creation.
- Session writes require a CSRF token; API-key calls do not use cookies.
- Every API response sets strict security headers. Share pages add `X-Robots-Tag: noindex, nofollow`, `Referrer-Policy: no-referrer` and `Cache-Control: private, no-store`.
- Per-user hourly limits: share 60, export 30, import 20, preview 60 (`SHEETS_RATE_LIMIT_<NAME>`). Public share pages are limited per IP (120 / minute). Agent proposals are capped by `max_proposals_per_hour`.
- CSV export guards against formula injection (cells starting with `= + - @`, tab or CR).
- Mutations are written to `audit_logs`. Share audit entries carry only a 6-character token prefix.

## Running the checks

```bash
vendor/bin/phpunit                                       # PHP
python3 -m venv .venv && .venv/bin/pip install -e '.[dev]'
.venv/bin/python -m pytest tests/python -q --cov=sheets_sdk --cov=smcp_plugin/sheets --cov-report=term-missing
```

The Python suite includes `tests/python/test_live_php_roundtrip.py`. It starts an ephemeral `php -S` on a free port with a temp SQLite database (companion enabled with a throwaway poll key, plus a second, companion-off server) and drives the SDK and plugin end to end. The server is killed in `finally`, and the test skips itself when `php` is unavailable.

---

Docs license: CC BY-SA 4.0 ([LICENSE-DOCS](../LICENSE-DOCS)).
