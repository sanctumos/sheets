# Sanctum Sheets v1 — Architecture & Worktree Build Plan

**Board:** Project #89 (`Sanctum Productivity Suite`) · **Repo:** `https://github.com/sanctumos/sheets` (local `/root/projects/sanctum-sheets`) · **Siblings:** Calendar Doc #1996, Notes Doc #2054, Docs Doc #2066.

Architecture source: Tasks Doc #2074.

## Product (Mark, 2026-12-21)

Sanctum Sheets is the spreadsheet / table app in the suite. Grist is a reference teardown, not a fork. House stack matches Calendar / Notes / Docs.

**In v1 (P0-3 visual lock applied — `docs/VISUAL-SPEC.md`)**
- Workbooks containing typed tables (columns + rows). Grid is the canonical editor.
- Column types: text, number, date, checkbox, single-select. v1 formulas are **column formulas**: a column may carry one formula, evaluated server-side for each row and stored as that row's value. It refers to other columns **in the same row by name** (`[Unit Price] * [Quantity]`). It may use `+ − × ÷`, `&` (join text), the comparisons `= ≠ < > ≤ ≥`, parentheses, and exactly `SUM / MIN / MAX / AVERAGE / COUNT / ROUND / IF / AND / OR / CONCAT`. Each column may also show one **footer aggregate** (Sum / Count / Average / Min / Max) over the rows currently shown. **No A1 cell references, no cross-row or cross-table references,** and no Excel/Sheets formula compatibility. A1 addresses (name box, column letters, row numbers) are for navigation only. The locked syntax is in `docs/VISUAL-SPEC.md` §6.
- Filters, sort, and FTS5 search across cell text.
- Optimistic `version` lock on row/workbook saves: stale save returns `409` with the live snapshot.
- Soft edit lease as a courtesy, not a hard block.
- Immutable revisions, restore as a new version.
- Agent proposals (cell/row patch) that a human accepts or rejects.
- CSV import and CSV export.
- Read-only public share links.
- Four Sanctum skins (`hey`, `ledger`, `brutalist`, `obsidian`).
- Configurable companion pull bridge. Companion name default `Companion`. Server never calls an LLM.
- Python SDK + SMCP plugin.
- House dual license: code AGPL-3.0-or-later, docs/screenshots CC BY-SA 4.0.

**Out of v1**
- Real-time multiplayer cursors / CRDT / WebSockets.
- Excel / Google Sheets formula compatibility, pivot engines, charts.
- Forking or wrapping Grist, NocoDB, or Baserow as the product.
- Files / Drive, Forms.
- Hostname / deploy until Mark orders hosting.

## Layer Boundary
- Pure app-layer PHP 8.3 + SQLite (`db/sheets.db` outside `public/`), zero runtime Composer deps, real `public/**/*.php` entrypoints, no `.htaccess` / nginx rules.
- Agents talk to Sheets via `/api/*.php` with per-agent keys and policies.
- Copy auth, CSRF, audit, skins, and companion-shell patterns from `sanctum-docs` / `sanctum-notes` / `sanctum-calendar`.
