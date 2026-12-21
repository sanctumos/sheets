# Sanctum Sheets — Visual & UX Contract (P0-3, LOCKED)

> **Status:** LOCKED (P0-3). This file supersedes `docs/UX-CANDIDATES.md` wherever the two disagree. **Where this spec and the candidates differ, this spec wins**; §0.2 lists every deliberate difference.
> **Lock inputs:** Athena's critique and the lock table in [`ATHENA-UX-DECISIONS.md`](ATHENA-UX-DECISIONS.md) · Otto's P0-3 lock rules · Architecture Tasks Doc #2074 (working copy `ARCHITECTURE.md`) · Visionboard Tasks Doc #2075 (working copy `VISIONBOARD.md`) · the shipped P1-1 schema (`tools/migrations/001_initial.sql`), config (`public/includes/config.php`) and the shipped P1-3 workbook/table/row/revision code (`public/includes/{workbooks,tables,revisions}.php`).
> **Implemented by:** the P2–P5 slices in Doc #2074. UI slices SHOULD land in the same order as Notes' and Docs' P5 slices (shell + skins → workbook grid → proposals/agents → companion), so tested sibling CSS keeps porting 1:1.
> **Sibling contracts:** `sanctum-docs/docs/VISUAL-SPEC.md` (cited **Docs §n**), `sanctum-notes/docs/VISUAL-SPEC.md` (**Notes §n**) and `sanctum-calendar/docs/VISUAL-SPEC.md` (**Cal §n**). Sheets mirrors their skin system, overlay rule, public-page rule and contrast method. Deviations are marked **Δ Docs**.
> **Stack:** PHP 8.3 + SQLite (FTS5) + Bootstrap 5.3 + vanilla ES modules + CSS custom properties. No Node, no SPA, no build step. No `.htaccess`. No hostname or deploy work.
> **Keywords:** **MUST**, **MUST NOT** and **SHOULD** are normative. Anything not stated here follows `UX-CANDIDATES.md`, unless that conflicts with this file.

**Guiding rule:** each screen has one main job and one primary button. If a feature needs a tutorial, it is not in v1.

---

## 0. Locked decisions

### 0.1 Locks

Sources: `ATHENA-UX-DECISIONS.md` §1 (verbatim critique) and §2 (lock table). Athena accepted forks #1–3, #6–9, #12, #13 and #15–17 and calls 1, 2, 4–6, 8, 9, 11 and 14–16 as recommended. She changed calls 3, 7, 10 and 11 and added rules for formulas, paste and undo. Forks she did not name (#5, #10, #11, #14) take the candidates' recommended pick plus her related additions (Otto rule 3).

| # | Decision | Spec |
|---|---|---|
| L1 | **Formula model C (hybrid).** Column formulas, plus one filter-aware **footer aggregate** per column. **No A1 references inside formulas**; A1 is navigation only. | §6 |
| L2 | **Formula language, exactly:** `+ − × ÷`, `&`, `= ≠ < > ≤ ≥`, parentheses, literals, `[Column]` references, and the ten functions `SUM MIN MAX AVERAGE COUNT ROUND IF AND OR CONCAT`. Nothing else. | §6.2 |
| L3 | **One-line formula hint** inside the add-column popover: the three allowed patterns with examples. That is the whole formula tutorial. | §5.7, §6.6 |
| L4 | **Footer aggregate:** shared, per column (part of the table's design); computed over the rows currently **shown**. | §6.7 |
| L5 | **Always-editable grid** is a **named exception** to Docs' read-first View. The lease is taken silently, never blocks, and appears only as one muted line. | §0.3, §5.13 |
| L6 | **In-session cell undo:** `⌘/Ctrl+Z` / `⌘/Ctrl+Shift+Z`, a client-side stack for cell edits in the current page session. Revisions cover everything across sessions. | §5.6 |
| L7 | **Paste:** skips read-only formula cells (they keep their computed values), shows one toast ("3 cells skipped — formula column"), and **never** surfaces a `422`. A paste or clear that would change **more than 20 existing cells** cuts a revision first. | §5.5 |
| L8 | **Revisions:** cut at session end, before every risky operation, on each accept, and on `Name this version…`. **Snapshot split:** whole-workbook snapshots while `snapshot_json` stays under **4 MiB**; per-table snapshots beyond that, at the same boundaries. **Restore is whole-workbook only.** | §8 |
| L9 | **Diff row names** come from the first-column value **as of that revision**, never from row numbers. | §8.3 |
| L10 | **Proposals:** a global queue, a per-workbook banner, one decision at a time, **no bulk anything**. Default `max_proposals_per_hour` is **20 per agent**, and an admin can raise it. | §9, §11 |
| L11 | **Share:** a neutral `/share.php` table page, a 1,000-row render cap, fixed `--share-chip-*` tints, and personal hides never applied. The modal states "Everyone with the link sees **every column**." | §13 |
| L12 | **Display formats:** none. Numbers are shown plain with locale grouping and their stored precision. Dates are ISO `YYYY-MM-DD`. There is **no** `Decimals` option. | §5.16 |
| L13 | **Grid font:** the UI sans in `hey`, `ledger` and `obsidian`; IBM Plex Mono in `brutalist`. Ledger's serif never appears in cells. | §16.3 |
| L14 | **Limits:** **1,000** rows per paste · **10,000** rows per CSV import · **200** rows per windowed fetch. | §5.15 |
| L15 | **Drawer:** exactly 3 tabs, `Row · History · {SHEETS_COMPANION_NAME}`. **No comments in v1.** | §10 |
| L16 | **Companion:** the name comes only from `SHEETS_COMPANION_NAME` (shipped default `Companion`). It is enabled by `SHEETS_COMPANION_ENABLED` (shipped default off). No persona. The bubble is hidden on the grid. | §14 |
| L17 | **Nav:** `Sheets · Proposals (n) · Agents · ⚙ Settings`, plus a `Search ⌘K` button. | §2.4 |
| L18 | **Two screens:** a workbook list, then a workbook page that shows one table's grid with the other tables as tabs. No table-list screen, no folders. | §4, §5 |
| L19 | **Personal views:** filter, one sort key and hidden columns live in the URL and `localStorage`, and are never shared. An edited row that stops matching stays visible with a `≠ filter` tag. No saved named views. | §5.9 |
| L20 | **Grid chrome:** one toolbar line (undo/redo · name box · `fx` · `Filter · Sort · n hidden`), a frozen header with muted column letters, and **no ribbon or menus**. Row numbers are **display positions**. | §5.2–5.4 |
| L21 | **Record card:** the `Row` tab. It is also the mobile editor and the `Edit & Accept` surface. | §5.12 |
| L22 | **Import:** one mapping screen. An ambiguous date order asks one question for the whole file. Text columns with ≤ 20 distinct values import as Select. Export has a CSV-injection guard. There is no "Replace this table" option. | §7 |
| L23 | **Search:** one `#cmdk-modal`. Opening a row result that a personal filter hides clears that filter and shows an Undo toast. | §15 |
| L24 | **Skins:** `hey`, `ledger`, `brutalist`, `obsidian`. `--sheet-*` tokens are ported 1:1 from `--doc-*`, plus the Sheets-only tokens. `--sheet-opt-1…6` = Calendar `--cal-ev-1…6`. `/share.php` uses `--share-*` only. | §16 |
| L25 | **Agent policy labels:** `Read-only · Propose · Full control`. The enum stays `read_only / propose / full_manage` (default `propose`). | §11 |
| L26 | **Row order:** new rows append; there is no drag-reorder. Sort depth is one key. Import has no Replace. | §5.9, §7 |
| L27 | **Out of v1:** as listed in §18. | §18 |

### 0.2 Where this spec differs from `UX-CANDIDATES.md`

These differences are deliberate. Implementers follow the **Locked here** column, not the candidates.

| Topic | Candidates | **Locked here** | Reason |
|---|---|---|---|
| Formula operators | `+ − × ÷` only | Also `= ≠ < > ≤ ≥`, `&` | Athena: `IF` without comparisons does nothing (L2) |
| Formula functions | `SUM MIN MAX AVERAGE ROUND IF`; "may add COUNT, CONCAT" | Exactly `SUM MIN MAX AVERAGE COUNT ROUND IF AND OR CONCAT` | Athena (L2) |
| Formula disclosure | A quiet disclosure only | The disclosure **plus** a one-line hint showing three patterns | Athena (L3) |
| Cell undo | Not mentioned | `⌘/Ctrl+Z` stack for in-session cell edits, plus visible `↶ ↷` buttons | Athena: "blocking for P0-3" (L6). The buttons follow the sibling rule that every shortcut decorates a visible control. |
| Paste into formula cells | "Read-only in … paste" | **Skipped**, computed values kept, one toast, never a `422` | Athena (L7) |
| Large paste | No revision | More than 20 existing cells changed → revision first. The same rule applies to a range clear. | Athena (L7) |
| Snapshot size | Open | Whole-workbook under 4 MiB, per-table beyond; restore whole-workbook only | Athena call 3 (L8) |
| Share modal | Current-version line only | Adds "Everyone with the link sees **every column**." | Athena call 10 (L11) |
| `max_proposals_per_hour` default | 60 (schema default) | **20** per agent, admin-raisable | Athena call 7 (L10). Schema follow-up in §0.4 B2. |
| Number formats | No formats, or one `Decimals` option | No options at all | Athena call 11 (L12) |
| Diff row naming | "First-column value" | "First-column value **as of that revision**" | Athena (L9) |
| Paste / import / fetch limits | Suggested | Locked at 1,000 / 10,000 / 200 | Athena call 13 (L14) |
| Range selection, copy and cut | Only paste specified | `Shift`+arrows / drag select a rectangle; `⌘C`, `⌘X`, `Delete` act on it | Undo and paste need a defined selection |
| Formula glyph | "Cells carry a small `=` glyph" | The `=` glyph sits in the **column header** and the `fx` bar; cells carry none | 32px rows have no room for a glyph in every cell; the header names the whole column |
| Multi-row delete | Not specified | Select whole rows in the gutter → `Delete {n} rows`; a revision is cut first when n > 1 | Destructive bulk edits always have a revision (Athena's paste reasoning) |
| Row delete with pending proposals | Not specified | The confirm line says "Also discards {n} pending proposal(s)" | `proposals.row_id … ON DELETE CASCADE` |
| `Full control` confirm text | Docs wording | "This agent will change your tables without asking. A version is saved before its first change, so you can restore." | Row writes do not cut revisions, so the Docs sentence "Every change stays in History" would be false (§8.1) |
| Import over the cap | Not specified | A file with more than 10,000 data rows is refused whole, never partly imported | Honest limits (L14) |
| Obsidian `row-selected-bg` | `#2d281f` (1:1 from Docs) | **`#231f18`** | Contrast: `text-muted` on it measured 4.13:1 (§16.5) |
| Grid line colour | Unspecified | Per-skin values ≥ 3:1 | Cells are interactive components (§16.5) |
| Ledger fonts | Ledger loads Crimson Pro only | Ledger also loads IBM Plex Sans for the grid | L13 |
| Bubble pages | Home, Proposals, Agents, Settings | Same; also hidden on `import.php` and `history.php` (`data-sheet-mode="grid"`) | Those pages are full-width tables too |

### 0.3 Named exception — the always-editable grid (Δ Docs)

> **Do not "fix" this.** Docs (and any later suite whose canonical object is a document) opens read-first in a View with an `Edit` button. **Sheets does not.** The grid is editable the moment it loads, with no `Edit` button, no mode switch and no `Done`.

- **Why it exists:** a spreadsheet with an `Edit` button fails the "ready to type" test every user brings (VB §2, EtherCalc; Athena's sibling-suite check). Cells commit one at a time with a **row** `version`, so two people editing different rows never conflict, and the workbook lease is only a courtesy.
- **How it is bounded:** the lease is taken **silently** on the first committed edit. It **never blocks** a save, a paste, an accept or a restore. It never counts down and never expires visibly. It appears only as **one muted line** under the workbook title ("{name} is editing"), shown to other users (§5.13). Conflicts are decided per row by `version`, with a banner and no silent overwrite (§5.14).
- **Where it does not apply:** `/share.php` (always read-only) and a trashed workbook (read-only until restored, §4.3).
- Future suites MAY cite this section when their canonical object is a grid or record set. They MUST NOT cite it to remove Docs' read-first View.

### 0.4 Shipped backend vs this lock (follow-ups, not done in P0-3)

The product lock wins. These shipped behaviours are the backend's current state, which later slices MUST bring into line. No schema column was invented for any of them.

| # | Shipped (P1-1 / P1-3) | Product lock | Follow-up |
|---|---|---|---|
| B1 | `revisions.php`: every revision is a whole-workbook `snapshot_json` with an **8 MiB** hard cap (`SHEETS_SNAPSHOT_MAX_BYTES`, `413 revision.snapshot_too_large`). | Whole-workbook while under **4 MiB**; per-table beyond that; restore whole-workbook only (L8, §8.2). | A later revisions slice adds the per-table form **inside `snapshot_json`** (a new `format` string; `sheet_revisions` keeps its columns and `UNIQUE (workbook_id, version)`). The 8 MiB cap stays as the per-row ceiling. |
| B2 | `agent_policies.max_proposals_per_hour DEFAULT 60`. | Default **20** (L10). | A migration changes the default to 20, or policy creation always writes 20 explicitly. Until then, the Agents screen and the policy API MUST write 20 for new policies. |
| B3 | `sheet_columns.options_json` is a **list** of `{label, slot}` for `single_select` and `[]` for every other type (`sheetsNormalizeOptions`). | The footer aggregate is stored per column in `options_json` (call 2, L4). | The P2-2 or P3 slice defines a backward-compatible shape (e.g. `{"options":[…],"footer":"sum"}`, still accepting the bare list) and migrates the stored values. No new column. |
| B4 | `sheet_columns.formula` is opaque text. It is accepted on any `col_type`, including `single_select`, and cell writes into formula columns are not blocked. | Formulas are parsed and validated on save, cannot sit on Select columns, are stored by column **id**, and their cells are read-only (§6). | P2-2 (formula engine) enforces this, including a `422` for direct writes and proposals that target formula cells. |
| B5 | A revision is cut after each structural write, on `snapshot-workbook` and on restore. Row and cell writes never cut a revision. | Revisions are also cut **before** risky operations, at session end, on accepts and before a `full_manage` agent's first write (§8.1). | The revisions slice adds the "cut first if row writes exist since the latest revision" step and session-end cuts. |
| B6 | `proposals.row_id … ON DELETE CASCADE`, `proposals.table_id … ON DELETE CASCADE`. | Deleting a row or table discards its pending proposals, and the UI says so (§5.12, §5.11). | None. This is a fact the UI must surface. |
| B7 | `col_type` is spelled `single_select`; checkbox cells store `'1'`, `'0'` or `''`. | The UI label is `Select`. An unchecked box is `'0'` or `''`. | None. |
| B8 | `list-rows` defaults to 200 rows (max 1,000). | 200 rows per windowed fetch (L14). | None. This already matches. |
| B9 | Lease acquire returns `409 lease.held` unless `force`; the lease never gates row or structural writes. | The client **never** forces; the lease never blocks (§5.13). | None. This already matches. |
| B10 | `create-workbook` creates an **empty** workbook (no tables). | `+ New workbook` opens with `Table 1`, a Text column `Name`, one empty row and A1 selected (§4.2). | The admin UI slice creates this default structure server-side in the same request (one transaction, one v1 revision). The API's empty-workbook behaviour stays for agents. |

### 0.5 Replacement Architecture line (for Otto to apply to Tasks Doc #2074)

The architecture doc is **not** edited by P0-3. Replace this line in Doc #2074 ("In v1"):

> Column types: text, number, date, checkbox, single-select. v1 formulas stay a small documented subset (SUM / COUNT / basic arithmetic / cell refs) unless P0 decides otherwise.

with:

> Column types: text, number, date, checkbox, single-select. v1 formulas are **column formulas**: a column may carry one formula, evaluated server-side for each row and stored as that row's value. It refers to other columns **in the same row by name** (`[Unit Price] * [Quantity]`). It may use `+ − × ÷`, `&` (join text), the comparisons `= ≠ < > ≤ ≥`, parentheses, and exactly `SUM / MIN / MAX / AVERAGE / COUNT / ROUND / IF / AND / OR / CONCAT`. Each column may also show one **footer aggregate** (Sum / Count / Average / Min / Max) over the rows currently shown. **No A1 cell references, no cross-row or cross-table references,** and no Excel/Sheets formula compatibility. A1 addresses (name box, column letters, row numbers) are for navigation only. The locked syntax is in `docs/VISUAL-SPEC.md` §6.

---

## 1. Routes

| Route | Screen | Primary button | Top-nav item |
|---|---|---|---|
| `/admin/index.php` | **Home**: workbook table plus a Trash section (§4) | `+ New workbook` (outline `Import CSV`) | **Sheets** |
| `/admin/workbook.php?id={id}&t={table_slug}[&sort=&f=&hide=]` | **Workbook page**: the grid of one table (§5) | `+ Row` | **Sheets** |
| `/admin/import.php?mode=workbook\|table\|append[&wb={id}&t={slug}]` | Map a CSV's columns and import it (§7) | `Import {n} rows` | **Sheets** |
| `/admin/history.php?wb={id}&a={v}&b={v}` | Compare two revisions (§8.4) | `Restore as v{n+1}` | **Sheets** |
| `/admin/proposals.php[?wb={id}]` | Decide agent proposals one at a time (§9) | `Accept` (per card) | **Proposals (n)** |
| `/admin/agents.php` | Agent policies (§11) | `Save policy` (per row) | **Agents** |
| `/admin/settings.php?tab=appearance\|share\|webhooks` | Settings (§12) | `Save` | **Settings** |
| `/admin/companion.php` | Full-screen companion (§14) | `Send` | none |
| `/admin/export.php?wb={id}&t={slug}&format=csv[&shown=1&…view params]` | Download, not a screen (§7.4) | n/a | n/a |
| `/share.php?token=…[&t={slug}][&format=csv]` | Public read-only workbook (§13) | none (`Download CSV`) | n/a |

- `id` and `wb` take workbook ids. `t` takes a `sheet_tables.slug`. A missing or unknown `t` opens the first table (`sort_order`) and rewrites the URL with `history.replaceState`.
- Row numbers and A1 addresses MUST NOT appear in any route, link, proposal, share link or companion context (rows are referred to by `row_id`, §5.3).
- These routes MUST NOT exist: `/admin/search.php` (§15), `/admin/tables.php` or any table-list screen, `/admin/views.php` or any saved-view route, `/admin/comments.php`, `/admin/trash.php`, any chart, pivot, form or dashboard route, any bulk-proposal endpoint (§9.4), and any XLSX/ODS import or export.

---

## 2. Global chrome & required HTML attributes

### 2.1 `<html>` (every `/admin/*` page)

```html
<html lang="en" data-bs-theme="light|dark" data-skin-comp="hey|ledger|brutalist|obsidian">
```

Identical to Docs §2.1: skin CSS is scoped to `html[data-skin-comp="<slug>"]`, and `data-bs-theme="dark"` is used only for `obsidian`. **Skin resolution chain:** `?preview_skin=` (admins only, not persisted) → `users.skin_slug` → `app_settings['default_skin_slug']` → `hey`. An unknown slug falls through to the next step. `/share.php` MUST NOT carry `data-skin-comp`.

### 2.2 `<body>` state

```html
<body data-sheet-overlay="closed|open" data-sheet-mode="grid|none">
```

- **`data-sheet-overlay`** is `open` while **any** offcanvas, modal or sheet is shown: `#sheet-drawer`, `#cmdk-modal`, the Share modal, the add-column popover **when shown as a sheet below 768px**, the record card sheet, the mobile Menu sheet and every confirm modal. It is driven by `show.bs.*` / `hidden.bs.*` with an **open-count**, not a boolean. Non-modal popovers (the header `▾` menu, the `Filter…` popover, the desktop add-column popover, the tab `▾` menu, tooltips) do **not** change it.
- **`data-sheet-mode`** is `grid` on `workbook.php`, `import.php` and `history.php` (every page whose main job is a wide table), and `none` everywhere else.
- The companion bubble is hidden by CSS alone (§14):

```css
body[data-sheet-overlay="open"] .sheet-companion-bubble,
body[data-sheet-mode="grid"]    .sheet-companion-bubble { display: none; }
```

So the bubble can never cover the last visible columns, the footer aggregates, a scrollbar, `Accept`, `Restore` or a confirm button.

### 2.3 `<main>` companion context

```html
<main id="sheet-main" data-companion-context='{"page":"workbook","workbook_id":7,"workbook_version":42,"table_id":19,"row_id":311,"column_id":88,"filter_active":true,"focused_proposal_id":null}'>
```

- JSON with **exactly these keys**: `page`, `workbook_id`, `workbook_version`, `table_id`, `row_id`, `column_id`, `filter_active`, `focused_proposal_id`. `page` ∈ `sheets | workbook | import | history | proposals | agents | settings | companion`. Absent concepts are `null`, never omitted. `filter_active` is a boolean (`false` off the workbook page).
- Pages update it client-side when the table, active cell, workbook version, filter state or focused proposal changes. The companion tab reads it at send time.
- Server output: `htmlspecialchars(json_encode($ctx), ENT_QUOTES)`.
- **Cell content, row numbers, A1 addresses, column names and filter values MUST NOT be placed in this attribute.** The companion fetches content by id under its own policy.

### 2.4 Top navigation (`≥ 768px`)

```
[▦ Sheets]   Sheets · Proposals (2) · Agents          [ Search ⌘K ]          ⚙ Settings
```

- Exactly **3 items + Settings**, in this order; Settings is right-aligned. `Search ⌘K` is a **button** that opens `#cmdk-modal`, not a nav item.
- **Proposals badge:** `badge rounded-pill.sheet-nav-badge` with the pending count, polled every 60s. It is hidden at 0 and never renders "0". Colours: `--sheet-accent` / `--sheet-on-accent`.
- `Sheets` is active on `index.php`, `workbook.php`, `import.php` and `history.php`.
- Tables, History, Import, Trash, Recent, Shared and views MUST NOT be nav items.
- **Below 768px** the navbar shrinks to a 48px header (brand glyph and page title; on the workbook page, the title and `Table ▾`). Navigation moves to the bottom bar's `Menu` sheet (§3.2).

### 2.5 Shared component hooks (normative for JS and tests)

| Element | Selector & attributes |
|---|---|
| Overlay / mode | `body[data-sheet-overlay="closed\|open"][data-sheet-mode="grid\|none"]` |
| Companion context | `main#sheet-main[data-companion-context]` (§2.3) |
| Home | `section#sheet-home` · row `tr.sheet-wb-row[data-workbook-id]` · Trash `section#sheet-trash` (absent when empty) · trash row `tr.sheet-trash-row[data-workbook-id]` |
| Workbook | `section#sheet-workbook[data-workbook-id][data-version]` · title `h1#sheet-title` · save state `#sheet-save-state` · lease line `#sheet-lease-line` · proposals banner `#sheet-proposals-banner` · trash banner `#sheet-trash-banner` |
| Banners | Row 409: `#sheet-conflict-banner[data-row-id]` · structure 409: `#sheet-structure-banner` |
| Toolbar | `div#sheet-toolbar[role="toolbar"]` · `button#sheet-undo` · `button#sheet-redo` · `input#sheet-namebox` · `#sheet-fx` (`input` for editable cells, `output` for formula cells) · `button#sheet-filter-btn` · `button#sheet-sort-btn` · `button#sheet-hidden-btn` |
| Filter chips | `div#sheet-filter-chips` (absent when no filter) · chip `.sheet-filter-chip[data-column-id]` |
| Grid | scroll box `div#sheet-grid-scroll` · `table#sheet-grid[role="grid"][data-table-id][aria-rowcount][aria-colcount][aria-multiselectable="true"]` |
| Column header | `th.sheet-col[role="columnheader"][data-column-id][data-col-type="text\|number\|date\|checkbox\|single_select"][data-formula="0\|1"][aria-sort]` · add column `th.sheet-col-add` |
| Row | `tr.sheet-row[data-row-id][data-row-version][aria-rowindex][data-filter-miss="0\|1"][data-conflict="0\|1"]` · gutter `th.sheet-gutter[role="rowheader"]` · add-row line `tr.sheet-row-add` |
| Cell | `td.sheet-cell[role="gridcell"][data-column-id][aria-selected][aria-readonly][data-error="0\|1"]`; the active cell also has `[data-active="1"]` |
| Option chip | `span.sheet-opt[data-slot="1..6"]` |
| Footer | `div#sheet-footer` · count `#sheet-rowcount` · aggregate `output.sheet-agg[data-column-id][data-agg="sum\|count\|average\|min\|max"]` |
| Table tabs | `nav#sheet-tabs[role="tablist"]` · `a.sheet-tab[role="tab"][data-table-id][aria-selected]` · `button#sheet-tab-add` · mobile `select#sheet-table-select` |
| Add column | `form#sheet-col-add` · type segment `input[name="col_type"][value="text\|number\|date\|checkbox\|single_select"]` · `details#sheet-col-formula` · hint `p#sheet-formula-hint` |
| Shared drawer | `#sheet-drawer.offcanvas.offcanvas-end[data-drawer-tab="row\|history\|companion"]`. Exactly **one** in the DOM. |
| Drawer tabs | `#sheet-drawer [role="tab"][data-tab="row\|history\|companion"]`. Exactly **3**. |
| Record card | `form#sheet-row-card[data-row-id][data-row-version]` |
| Cell diff | `table.sheet-diff` · row `tr.sheet-diff__row[data-op="add\|del\|chg"]` · cells `td.sheet-diff__del`, `td.sheet-diff__add` |
| Command palette | `#cmdk-modal.modal` · `#cmdk-input` · `[role="option"][data-workbook-id]`, `[role="option"][data-row-id]` or `[role="option"][data-action]` |
| Proposal card | `article.sheet-proposal[data-proposal-id][data-proposal-type="cell_patch\|row_patch"][data-workbook-id][data-row-id][data-base-version][data-stale="0\|1"]` |
| Agent chip | `span.sheet-agent-chip` |
| Import | `form#sheet-import[data-mode="workbook\|table\|append"]` · column mapper `.sheet-import-col[data-index]` |
| Toast | `#sheet-toast[aria-live="polite"]` |
| Companion bubble | `button.sheet-companion-bubble[aria-label="Ask {SHEETS_COMPANION_NAME}"][data-attention="0\|1"]` |
| Mobile bottom bar | `nav#sheet-bottom-bar` with `[data-bb="back\|search\|new\|menu"]` |

---

## 3. Responsive geometry (exact)

Bootstrap 5 breakpoints, mobile-first (`min-width`). Every width is **one canvas**, and there is no rail (**Δ Docs**: no folders exist).

| Range | Workbook page | Row height | Name box + `fx` | Drawer | Navigation | Bubble (non-grid pages) |
|---|---|---|---|---|---|---|
| `< 768px` | header (title + `Table ▾`) → filter chips → grid → footer | **44px** | **Hidden** | `offcanvas-bottom`, `h-100` | 48px header + bottom bar | `right:16px; bottom: calc(16px + var(--sheet-bottom-bar-h) + env(safe-area-inset-bottom))` |
| `768–1199px` | header → toolbar → filter chips → grid → footer → tabs | **32px** | Shown | `offcanvas-end`, 420px, overlays | Top nav | `right:24px; bottom:24px` |
| `≥ 1200px` | same; more columns show | 32px | Shown | same | Top nav | same |

- **Vertical stack on the workbook page (≥ 768px):** top nav · workbook header (56px) · toolbar (`--sheet-toolbar-h`, 40px) · filter chip row (36px, only while a filter is active) · grid (fills the remaining height, `min-height: 240px`) · footer (`--sheet-footer-h`, 32px) · table tabs (`--sheet-tabs-h`, 40px). The page itself does not scroll vertically at ≥ 768px; the grid box does.
- **Grid box:** `div#sheet-grid-scroll { overflow: auto; max-width: 100%; }`. **Sticky:** the column-header row (`top: 0`), the row-number gutter (`left: 0`, `--sheet-gutter-w` 48px) and **the first column** (`left: var(--sheet-gutter-w)`). The sticky corner cell is the top-left gutter cell.
- **Columns:** default width `--sheet-col-w` (160px), min 64px, max 480px, resized by dragging the header's right edge (a 6px hit area) or with `Alt+←/→` on a focused header (16px steps). Widths are **personal**: `localStorage['sheet.colw.{user_id}.{table_id}']`. They are never stored in the workbook.
- The drawer always **overlays**; it never reflows the grid.
- P5 Playwright gates run at `390×844` and `1280×800`.

### 3.1 Zero horizontal overflow (hard requirement)

At `390×844` and `1280×800`, on every `/admin/*` route, `/share.php` and its 404, in all 4 skins, with the drawer closed **and** open:

```js
document.documentElement.scrollWidth <= window.innerWidth   // MUST be true
```

Required CSS:

1. Every grid/flex child of the page shell sets `min-width: 0`.
2. The only wide boxes are `#sheet-grid-scroll`, the import preview, `table.sheet-diff`, the share-page table box and `#sheet-tabs`. Each scrolls **inside** itself (`overflow-x: auto; max-width: 100%`).
3. Titles and breadcrumbs use `overflow-wrap: anywhere`. Cells, tab names and footer aggregates use `text-overflow: ellipsis; white-space: nowrap; overflow: hidden`.
4. Action rows (workbook header, proposal cards, import header) use `flex-wrap: wrap`.
5. `#cmdk-modal` is `width: min(640px, calc(100vw - 32px))`.
6. The toolbar never wraps. Below 992px the `fx` bar shrinks (`flex: 1 1 0; min-width: 0`) before anything else does.

### 3.2 Mobile (`< 768px`)

```
   ‹         ⌕         ＋          ☰
  Back     Search     Row        Menu
```

- `nav#sheet-bottom-bar`, fixed, `height: var(--sheet-bottom-bar-h)` (56px) plus safe-area padding, on `--sheet-bg-surface` with a top border in `--sheet-border-strong`. Four targets, each ≥ 44×44px, with visible labels.
- **`‹ Back`**: workbook → Home. Disabled (`aria-disabled="true"`) on Home.
- **`⌕ Search`** opens `#cmdk-modal` (full-screen).
- **`＋`** is labelled **`Row`** on the workbook page, where it appends a row and opens the record card on it. On Home it is labelled **`New`** and acts as `+ New workbook`. It is hidden on other pages.
- **`☰ Menu`** opens an `offcanvas-bottom` sheet: on the workbook page, `Filter & sort…` · `Hidden columns…` · `Undo last edit` / `Redo` · `Share` · `History`; then on every page `Sheets · Proposals (n) · Agents · Settings` · the skin name · Sign out. The icon carries a 6px `--sheet-accent` dot while proposals are pending.
- **Editing on a phone:** tap selects a cell (2px active outline, as on desktop). A **second tap**, or `Edit` in the selection bar, opens the **record card** as a full-height bottom sheet, focused on that field (§5.12). Cells are never edited inline below 768px.
- The column header `▾` opens the same menu as on desktop, as a bottom sheet.
- The bottom bar is hidden on `/admin/companion.php`, and while the on-screen keyboard is up (`visualViewport.height < innerHeight * .75`).

---

## 4. Home and Trash (`/admin/index.php`)

### 4.1 Layout

Top to bottom:

1. `h1` `Sheets`, then right-aligned `Import CSV` (outline → `/admin/import.php?mode=workbook`) and **`+ New workbook`** (primary).
2. **Workbook table** (`section#sheet-home`): `Title · Tables · Updated · By`, sorted `updated_at` descending. `Tables` is the table count (tabular-nums). `By` is the display name of `updated_by_user_id`, with an `Agent` chip for agent accounts. The whole row is a link to the workbook. There are no folders and no grouping.
3. **`Trash (n)`** (`section#sheet-trash`): rendered **only when** at least one workbook has `trashed_at` set, and absent from the DOM otherwise. Rows: title · trashed date · **`Restore`** (outline) · `Delete forever` (text, `--sheet-danger`, confirm modal). Sorted `trashed_at` descending.

- **Empty state** (no live workbooks): "No workbooks yet." with the same two buttons repeated below it.
- Lease state, proposal counts and share state MUST NOT appear on Home.

### 4.2 New workbook

`+ New workbook` creates the workbook immediately (title `Untitled workbook`). It has one table, `Table 1`, with one Text column `Name` and **one empty row**. The workbook page opens with **A1 selected** and the title in inline-edit focus, so typing names the workbook and `Enter` or `Tab` moves into A1. This is EtherCalc's "ready to type" (VB §2). It creates revision v1 (shipped P1-3 behaviour).

### 4.3 Trash rules

- `Move to Trash` (workbook `⋯`) sets `trashed_at`, returns to Home and shows an Undo toast.
- `Restore` clears `trashed_at`. If a live workbook already uses its slug, the server appends `-2`, `-3`… and the toast says "Restored as {slug}".
- Opening a trashed workbook's URL shows the grid **read-only** (`aria-readonly="true"` on every cell, no `+ Row`, no toolbar edits) with a muted banner "In Trash · `Restore`". Writes return `409 workbook.trashed` (shipped).
- Trashed workbooks are excluded from the Home table, FTS5 results, the proposals queue (their cards are hidden, not deleted) and `/share.php` (the link 404s while trashed).

---

## 5. Workbook page (`/admin/workbook.php`)

### 5.1 Layout and header

```
 Sheets / Q4 pipeline ✎   Saved · Priya is editing                         ⧉   Share   ⋯   [ + Row ]
 ┌ 2 proposals for this workbook → Review ────────────────────────────────────────────────────────────┐
 ↶ ↷ [ C7 ▾ ] fx │ 4200                                                        Filter · Sort · 1 hidden
 Status: Won, Lost ✕ · Clear all                                                    ← only while filtered
 ┌────┬─────────────────────┬───────────────┬─────────────┬──────────────┬───────────────┬──────┐
 │    │ A  Aa Name        ▾ │ B  ◉ Status  ▾│ C  # Amount▾│ D  📅 Close ▾│ E  = Weighted▾│  +   │
 ├────┼─────────────────────┼───────────────┼─────────────┼──────────────┼───────────────┼──────┤
 │  1 │ Acme renewal        │ (Won)         │      12,000 │ 2026-11-30   │        12,000 │      │
 │  2 │ Birch & Co          │ (Lost)        │       3,400 │ 2026-12-02   │             0 │      │
 │⤢ 3 │ Cobalt expansion    │ (Won)         │ ┃    4,200┃ │ 2026-12-18   │         4,200 │ ≠ filter
 │  + │                     │               │             │              │               │      │
 ├────┴─────────────────────┴───────────────┴─────────────┴──────────────┴───────────────┴──────┤
 │ 17 of 240 rows · Clear filter                       Sum · 17 rows  58,300      Sum  41,880     │
 └──────────────────────────────────────────────────────────────────────────────────────────────┘
  Deals ▔▔▔▔ │ Contacts │ Notes │ +
```

- **Header** (left to right): breadcrumb `Sheets / {title}` (the title is editable inline: click or `F2` on the focused title; `Enter` saves, `Esc` cancels; this is a structural write using the workbook `version`) · the muted **save state** `#sheet-save-state` (`Saved` · `Saving…` · `⚠ Not saved`) · the **lease line** when relevant (§5.13) · then, right-aligned: `⧉` (opens the drawer on its last-used tab, default `Row`) · **`Share`** (outline, §13.1) · `⋯` · **`+ Row`** (primary).
- **`⋯`** holds, in order: `Name this version…` (a prompt for a note, max 200 characters; cuts a revision with it) · `History` (opens the drawer on History) · `Duplicate workbook` (creates `"{title} (copy)"` with all tables and values, then opens it) · divider · `Move to Trash` (Undo toast).
- **`+ Row`** appends an empty row at the end of the table (`sort_order` max + 1), scrolls to it and selects its first-column cell, ready to type. `⌘/Ctrl+Enter` does the same when the grid has focus.
- **Proposals banner** `#sheet-proposals-banner`: "{n} proposal(s) for this workbook → Review", muted, linking to `proposals.php?wb={id}`, shown only while `n > 0`.

### 5.2 Toolbar (`#sheet-toolbar`, 40px, ≥ 768px)

One line, never wrapping, with no ribbon and no menus:

1. **`↶` Undo · `↷` Redo** (`button#sheet-undo`, `#sheet-redo`; icon buttons with `aria-label` "Undo cell edit" / "Redo cell edit" and the shortcut in `title`). Disabled when their stack is empty (§5.6).
2. **Name box** `input#sheet-namebox` (72px, tabular-nums) shows the active cell's **column letter + displayed row number** (`C7`), or the range (`B2:D9`). Typing `C7`, a column letter, or a column **name** and pressing `Enter` jumps there (a name selects that column's cell in the current row). An unknown target shakes nothing; it shows "No cell C900 — this view has 240 rows" as the input's validation message.
3. **`fx` bar** `#sheet-fx`, which fills the remaining width:
   - **Editable cell:** an `input` showing the **raw stored value** (full text, unrounded number, ISO date, `TRUE`/`FALSE` for checkbox, the option label for Select). Editing here commits like the cell editor.
   - **Formula cell:** a read-only `output` showing the formula with **names** (`= [Amount] * [Probability]`), then an `Edit formula` link (opens §6.6). If the cell has an error, the bar shows `⚠ {message}` in `--sheet-warn` before the formula.
4. **Right side, as words:** **`Filter`** · **`Sort`** · **`{n} hidden`** (the last only when n > 0). When whole rows are selected (§5.5), these words are replaced by **`Delete {n} rows`** (text button, `--sheet-danger`) and `Cancel`.

### 5.3 Column header row (36px, frozen)

- **Each header cell:** a muted **column letter** (`A`, `B` … `Z`, `AA` …, by **display** order), a **type glyph** (`Aa` Text · `#` Number · `📅` Date · `☑` Checkbox · `◉` Select · `=` any formula column, which replaces the type glyph), the **column name** (ellipsis) and `▾`. Glyphs have `aria-hidden="true"`; the header's accessible name is "{name}, {type}{, formula}".
- **Letters and row numbers are display addresses.** They follow the current view: a hidden column takes no letter, and a personal sort or filter renumbers the rows. A1 addresses identify a cell *on screen only*. Nothing durable (formulas, proposals, history, share links, companion context, URLs) ever stores or shows them.
- The **active cell's** column letter and row number render weight 700 on `--sheet-range-bg`, so selection is never shown by colour alone.
- **Header `▾` menu** (a dropdown; a bottom sheet below 768px), in order:
  `Sort A→Z` · `Sort Z→A` (`Sort oldest→newest` / `newest→oldest` for dates, `1→9` / `9→1` for numbers) · `Filter…` · divider · `Rename…` · `Change type…` · `Options…` (Select only) · `Edit formula…` (formula columns only) · `Footer ▸ None · Sum · Count · Average · Min · Max` (only the aggregates valid for the type, §6.7) · `Hide` · `Move left` · `Move right` · divider · `Delete column`.
- **Column order is shared** (it is the table's design): `Move left/right` is a structural write using the workbook `version`. **Hiding is personal** (§5.9).
- **`+` header cell** (`th.sheet-col-add`, 44px wide) opens the add-column popover (§5.7).
- **MUST NOT exist:** a ribbon, a menu bar, font, colour, border or alignment controls, merge, a fill-down handle, freeze controls (the header, gutter and first column are always frozen), conditional formatting, and drag-to-reorder of columns or rows.

### 5.4 Cells and keyboard

- **Rendering by type:** Text is left-aligned, single line, with an ellipsis. Number is right-aligned with `font-variant-numeric: tabular-nums` (§5.16). Date is ISO and left-aligned. Checkbox is a centred real `input type="checkbox"` (`aria-label` = column name). Select is one chip (§5.8). An empty cell shows nothing.
- **Formula cells** are read-only (`aria-readonly="true"`) and render their stored value like any cell of their result type. An error renders `⚠` in `--sheet-warn` (left-aligned) with `data-error="1"`, and its message appears in the `fx` bar and in `title`. **A formula cell never renders as a silently blank cell.**
- **Keyboard (grid focused, not editing):** arrows move · `Tab` / `Shift+Tab` move right / left · `Home` / `End` go to the first / last column · `⌘/Ctrl+↑/↓` go to the first / last row · `PageUp` / `PageDown` move by a screen · **typing a printable character** replaces the cell and starts editing · `Enter` or `F2` edit, keeping the value · `Space` toggles a checkbox · `Delete` / `Backspace` clear the selection (§5.5) · `Shift+Enter` opens the record card · `⌘/Ctrl+Enter` adds a row.
- **Keyboard (editing):** `Enter` commits and moves down · `Tab` commits and moves right · `Shift+Enter` / `Shift+Tab` commit and move up / left · `Esc` cancels and restores the value · `Alt+Enter` inserts a newline in a Text cell (shown in the grid as `↵`) · `⌘/Ctrl+Z` is the input's own native undo while the editor is open.
- **Cell editors:** Text and Number use an inline `input` over the cell. Date uses an inline text input that accepts `YYYY-MM-DD`, with a small calendar button (native `input type="date"` picker). Select uses an inline listbox of the options, filtered by typing, where `Enter` picks. Checkbox toggles; it has no editor.
- **Commit:** each committed cell sends **one row update** with that row's `version` (shipped `update-row`). The row's `data-row-version` updates from the response. Invalid input never leaves the editor: the cell keeps focus and shows the reason as the input's validation message ("Expected a number such as -12 or 3.5"). A cell is never silently cleared.
- **Save state:** `Saving…` while any row update is in flight, `Saved` when none are. On a network failure: `⚠ Not saved` (reason in `title`). The unsaved cells keep their typed values with a 2px `--sheet-warn` outline, and are retried automatically every 10s and on `online`. While anything is unsaved, the browser `beforeunload` prompt is armed.

### 5.5 Selection, copy, paste and clear

- **Selection:** click selects a cell. `Shift+click` or `Shift`+arrows extend a **rectangle**. Dragging extends it. Clicking a row number selects the **whole row**; `Shift+click` on row numbers extends it to several whole rows. A column header click does **not** select the column (it focuses the header and its `▾`). The selected range has `--sheet-range-bg` and a 1px `--sheet-cell-active` border, and the active cell keeps its 2px outline.
- **Copy** (`⌘/Ctrl+C`): the range as TSV of the **displayed values in display order** (formula cells as values, checkboxes as `TRUE` / `FALSE`, dates ISO, numbers without grouping).
- **Cut** (`⌘/Ctrl+X`): copy, then clear (below).
- **Clear** (`Delete` / `Backspace` on a selection): sets the writable cells to empty. Formula cells are skipped (same toast as paste).
- **Paste** (`⌘/Ctrl+V`, plain text or TSV; HTML tables are read as their text grid):
  1. Fills from the active cell **right and down, in display order**. With a filter active, it fills **the rows shown**; rows the filter hides are never touched.
  2. **Row cap: 1,000 rows** per paste (L14). Above that, nothing is pasted, and a toast says "Paste up to 1,000 rows at a time — use Import CSV for more."
  3. Pasted rows beyond the last row **append new rows** (in pasted order). Pasted columns beyond the last column are **dropped** and counted in the toast. Paste never creates columns.
  4. **Formula cells are skipped**: they keep their computed values. The client never sends them, so a paste **never** surfaces a `422`. The skipped count is in the toast with Athena's wording: **"3 cells skipped — formula column"**.
  5. **Type-checked per column:** Number accepts plain and locale-grouped numbers (`1,234.5`). Date accepts ISO dates (and, for an unambiguous `DD/MM/YYYY` or `MM/DD/YYYY`, that date). Checkbox accepts `TRUE/FALSE/yes/no/1/0/x/✓` (empty = unchecked). Select accepts an existing option label (case-insensitive) and **never creates options**. Text accepts anything up to 10,000 characters. Values that don't fit are **left unchanged** and counted. Values beginning with `=` paste as **text**; they never become formulas.
  6. **One toast, one line**, listing only non-zero parts: "Pasted 48 cells · 3 cells skipped — formula column · 2 skipped — not a number · 1 column dropped." It has `Undo`.
- **Large-change guard (L7):** a paste, cut or clear that would **change the value of more than 20 cells in existing rows** cuts a revision **first** (change summary "Before paste into {table}" / "Before clearing cells in {table}"), then applies. New rows created by the paste do not count towards the 20. The toast then adds "· Version saved first".
- **Atomicity:** the paste SHOULD be sent as one request. Each row is still version-checked. Rows that conflict are not written and are reported by the 409 banner (§5.14: "{n} rows changed while you were pasting").
- **Whole-row selection** shows `Delete {n} rows` in the toolbar (§5.2). Deleting **more than one row** cuts a revision first. One row deletes with an Undo toast. The confirm text (n > 1) is "Delete {n} rows? A version is saved first." If any selected row has pending proposals, it adds "Also discards {m} pending proposal(s)." (B6).

### 5.6 In-session undo (L6)

- **Scope:** **cell values** changed by this user on this page since it loaded: typed commits, `fx` edits, checkbox toggles, record-card field commits, pastes, cuts and clears. Each paste, cut or clear is **one step**. Row add and row delete are not on the stack (row delete has its own Undo toast). Structural changes (columns, types, formulas, tables, import, restore, accept) are **not** on the stack; those are undone with `Restore`, because a revision is cut first (§8.1).
- **Keys and buttons:** `⌘/Ctrl+Z` undo · `⌘/Ctrl+Shift+Z` and `Ctrl+Y` redo, when the grid (not an open cell editor) has focus · toolbar `↶ ↷` (§5.2) · mobile `Menu → Undo last edit / Redo`.
- **One stack per table**, kept in memory only (never `localStorage`), **depth 100** steps. It is cleared on reload, on leaving the page, and for a table whose structure changes (a column added, deleted, retyped or re-formula'd; table restore). A new edit clears the redo stack.
- **An undo is a normal save.** It writes the previous values back through the same row update with the row's **current** `version`, so it can never overwrite someone else's change. If any row in the step has a version newer than the one this user wrote, that row is **not** undone, the step is dropped from the stack, and a toast says "Can't undo in "{row name}" — {name} changed it since." Nothing is silently overwritten.
- After an undo or redo, the affected range is selected and scrolled into view. If a personal filter hides the row, the change still applies and the toast says "Undid edit in "{row name}" (hidden by filter)."
- Undo never cuts a revision; it is a cell edit like any other.

### 5.7 Add column (`+` header, L3)

A popover (a bottom sheet below 768px) with one job:

```
 Name   [ Column 6                       ]
 Type   [ Aa Text | # Number | 📅 Date | ☑ Checkbox | ◉ Select ]
 ▸ = Compute with a formula
                                                   [ Add column ]
```

- **Name**, autofocused, default `Column {n}`, unique within the table (case-insensitive). On a clash: "There's already a column called Status."
- **Type**, a 5-segment control, default `Text`.
- **Select:** an options textarea, one option per line, max 100, each ≤ 100 characters, unique. Each option takes the next of the 6 colour **slots** in order (1…6, then repeating). The swatch preview beside each line uses `--sheet-opt-{slot}`. Options are stored as `{"label":"Won","slot":3}`, never as hex (shipped `sheetsNormalizeOptions`).
- **`= Compute with a formula`** (`details#sheet-col-formula`, closed by default). When opened:
  - The Type control relabels to **"Result"** and disables `◉ Select` (a formula column can't be a Select). The default result type is Number.
  - A formula input (`--sheet-mono`), prefilled `= `. Typing `[` offers a column-name list (`↑/↓`, `Enter` inserts `[Name]`).
  - **The hint, exactly one line** under the input (`p#sheet-formula-hint`, `--sheet-text-muted`, `.8125rem`):
    `Math: = [Price] * [Qty]   ·   Join: = [First] & " " & [Last]   ·   Check: = IF([Spent] > [Budget], "Over", "OK")`
    Nothing else is added: no link to docs, no function browser, no wizard.
  - Validation runs on input (debounced 300ms, server-side) and shows **one** inline message in `--sheet-warn` (§6.5). `Add column` stays disabled while it is invalid.
- **Primary `Add column`.** The new column is added at the right end and selected. A formula column computes every row at once (§6.4).

### 5.8 Change type, options and delete column

- **`Change type…`** opens a small modal with the 5 types (a formula column shows the 4 result types). Before confirming it shows a **dry-run line** from the server: "228 values convert · 12 can't become numbers and will be cleared." It **cuts a revision first** ("Before changing {column} to {type}"). Confirmation (`Change type`, primary) is required **only when values would be cleared**; otherwise the change applies at once with an Undo toast whose Undo restores that revision.
- **`Options…`** (Select): the same textarea as §5.7, plus a swatch button per line that cycles its slot. Removing an option that cells use shows "{n} cells use "Lost" and will be cleared." The usual revision-first rule applies.
- **Option chips:** `span.sheet-opt` uses `background: color-mix(in srgb, var(--sheet-opt-{slot}) var(--sheet-opt-fill-pct), var(--sheet-bg-surface))`, a `1px solid var(--sheet-opt-{slot})` border, `--sheet-text-primary` text, `.8125rem`, radius `--sheet-radius-sm` (0 in ledger and brutalist), and max-width 100% with an ellipsis. **Chips are the only colour inside the grid**, and their text is always `--sheet-text-primary` (Cal §4 rule).
- **`Delete column`** opens a confirm modal: "Delete {name}? {n} values will be removed. A version is saved first." When a formula uses it, the modal adds "Used by the formula in {Weighted}." The delete still proceeds, and those formula cells then show `⚠ [Amount] was deleted` until the formula is edited. It cuts a revision first.

### 5.9 Personal view: filter, sort, hide (L19)

- **Personal.** Filter, sort and hidden columns live in the query string (`&sort=-close&f=status:any:Won,Lost&hide=notes`, keyed by column **slug**), and the last state per table persists in `localStorage['sheet.view.{user_id}.{table_id}']`. They are **never** written to the workbook, never shown to other users, never applied to `/share.php` and never sent to the companion (except the boolean `filter_active`). Copying the URL shares the view by choice.
- **Filter** (`Filter` button or header `Filter…`): a popover listing columns. **One condition per column**, all ANDed. Conditions by type: Text *contains* · Number `= ≠ < >` and *is empty* · Date *before / after / between* and *is empty* · Checkbox *checked / unchecked* · Select *is any of* (checklist of options). Formula columns filter by their result type.
- **Active filters** show as removable chips in `#sheet-filter-chips` under the toolbar ("Status: Won, Lost ✕"), plus `Clear all`. The row appears only while a filter is active.
- **Sort:** **one key** (header menu or `Sort` button → column + direction). Text sorts case-insensitively; empties sort last in both directions. Without a sort, rows show in stored order (`sort_order`, i.e. creation order). There is **no** drag-reorder and **no** manual row order.
- **Hidden columns:** `Hide` in the header menu. **`{n} hidden`** in the toolbar opens a checklist with `Show all`. The first column cannot be hidden. Hiding is personal, and the Share modal says so (§13.1).
- **No-jump rule (verbatim lock):** a row edited so that it no longer matches the filter (or would move under the sort) **stays where it is** until the next reload, filter change or sort change. It is marked with a muted **`≠ filter`** tag (`--sheet-text-muted`, `.75rem`) at the end of its gutter cell and `data-filter-miss="1"`. Rows never jump while you type.
- **No saved named views in v1.**

### 5.10 Footer (`#sheet-footer`, 32px)

- **Left:** `{n} rows`, or **`{shown} of {total} rows · Clear filter`** while filtered (`Clear filter` is a link).
- **Under each column that has an aggregate** (aligned to that column, sticky with the grid's horizontal scroll): the footer aggregate (§6.7). It is right-aligned for numbers and labelled `Sum 58,300`, or **`Sum · 17 rows 58,300`** while filtered.
- `tabular-nums`, `--sheet-text-muted` for the labels and `--sheet-text-primary` for the values.

### 5.11 Table tabs (`#sheet-tabs`, ≥ 768px)

- A 40px strip under the footer on `--sheet-gutter-bg`, with one tab per table in `sheet_tables.sort_order`. The **active tab** is weight 600, `--sheet-text-primary`, `--sheet-bg-surface`, with a **3px `--sheet-accent` top rail**; inactive tabs use `--sheet-text-muted`. Selection is never shown by colour alone.
- After the tabs: **`+`** (`button#sheet-tab-add`) opens a menu: `New table` (creates `Table {n}` with one Text column `Name` and opens it with A1 selected) · `Import CSV as new table`.
- Each tab has a `▾` (shown on hover/focus and always on the active tab): `Rename…` · `Move left` · `Move right` · `Import CSV into this table` · `Export CSV` · `Export {n} shown rows` (only while a filter is active) · divider · `Delete table`.
- **`Delete table`** opens a confirm modal ("Delete {name}? {n} rows will be removed. A version is saved first."), adding "Also discards {m} pending proposal(s)." when relevant. It cuts a revision first. The last remaining table cannot be deleted (the item is disabled with a `title` explaining why).
- Overflowing tabs scroll inside the strip; the active tab is scrolled into view.
- **`< 768px`:** `select#sheet-table-select` (`Table ▾`) in the header, with `New table` as its last option. The tab `▾` actions move to `☰ Menu`.

### 5.12 Record card (`Row` tab, L21)

- Opened by the `⤢` that appears in the row-number gutter on hover or selection, by `Shift+Enter`, and on mobile by a second tap (§3.2). **While open, it follows the grid selection.**
- **Content:** a header with the row's name (first-column value, or `(blank)`) and `Row {display number} of {n}` (muted). Then **every column in table order, hidden ones included** (marked `hidden in your view`, muted), each as a label plus a typed input: Text as a `textarea` (auto-grow, max 10 rows), Number as a right-aligned input, Date as a date input, Checkbox as a switch, Select as a chip radio group, and formula fields as read-only values with `=` and their formula in muted text below.
- **Edits commit field by field** (on blur or `Enter`; `⌘/Ctrl+Enter` in a textarea) with the same row `version` as the grid. They go on the undo stack (§5.6). Validation messages appear under the field.
- **Footer:** `‹` previous / `›` next row (display order) · `Delete row` (text, `--sheet-danger`, Undo toast; with pending proposals, it first asks "Also discards {m} pending proposal(s)?").
- **`Edit & Accept` mode** (§9.3): the card opens prefilled with the proposal's values as an **unsaved draft**, with a banner "Reviewing {agent}'s proposal — **Save & Accept** keeps your edits; **Discard** returns it to Proposals." The card's primary reads **`Save & Accept`**.
- Below 768px the card is a full-height bottom sheet and is **the** editor (§3.2).

### 5.13 Lease (L5, named exception §0.3)

| Parameter | Value |
|---|---|
| Acquire | On the **first committed edit** of a page session, **only if no other user holds an unexpired lease**. The client never sends `force`. |
| TTL | **5 minutes** from the last heartbeat (`SHEETS_LEASE_TTL_SECONDS = 300`, shipped) |
| Heartbeat | Every **60s** while this user committed an edit in the last 60s; none while idle |
| Release | When this user has had no edit for 5 minutes, and SHOULD on `pagehide` via `navigator.sendBeacon` |
| Expiry | **Silent.** A lapsed lease looks exactly like no lease. |

- **One surface only:** `#sheet-lease-line`, "{name} is editing", in `--sheet-text-secondary` next to the save state. It is shown only to **other** users while the holder's lease is unexpired. It is never a banner, never "lease expired", never a countdown, and never shown on Home, tabs, search, History, proposal cards or `/share.php`.
- **The lease never blocks:** a user who does not hold the lease edits normally; their saves are decided by row `version` alone. `Accept` and `Restore` are never disabled by lease state. A proposal card whose target workbook is leased by another human shows the inline muted line "{name} is editing this workbook" and keeps `Accept` enabled (Docs §6.3 grammar).

### 5.14 Conflicts (`409`)

- **Row conflict** (stale row `version`; shipped `409` with the live row): the cell keeps **your** value, the row gets `data-conflict="1"` and a 2px `--sheet-warn` outline, and `#sheet-conflict-banner` pins above the grid:
  "⚠ Row "Acme renewal" changed while you were editing — Priya set Status to Won." with **`Use theirs`** (loads the live row; your value is dropped) and **`Keep mine`** (re-saves your values on top of the live version).
  - The banner uses `--sheet-text-primary` on `--sheet-bg-soft`, the `⚠` in `--sheet-warn`, and a 3px `--sheet-warn` left rail.
  - Several conflicts stack into one banner: "⚠ 3 rows changed while you were editing" with `Review` (steps through them one by one, using the same two buttons).
  - After a paste: "⚠ {n} rows changed while you were pasting — those rows weren't pasted." with `Review`.
- **Structure conflict** (stale workbook `version` on a column, table or title change): `#sheet-structure-banner`: "⚠ This table's columns changed — {name} {did what}, {ago}." with one button, **`Reload table`** (keeps the personal view; unsaved cell edits stay queued and re-validate against the new columns).
- Nothing is ever overwritten silently.

### 5.15 Large tables (L14)

- The grid fetches rows in **windows of 200** (`list-rows` `limit=200`, shipped default) as the user scrolls, with `aria-rowcount` = the total row count and `aria-rowindex` on each rendered row. Rows outside the window (plus a 200-row buffer) are not in the DOM.
- **Filter and sort run on the server** over the whole table; the client never filters or sorts only the loaded window. **Footer aggregates are computed server-side over every row matching the filter**, not the loaded window.
- The browser's `⌘F` is not a supported search (rows are windowed); `⌘K` is (§15).
- Paste ≤ 1,000 rows (§5.5) · import ≤ 10,000 rows (§7.1).

### 5.16 Number and date display (L12)

- **Numbers** display their **stored precision** with **locale digit grouping** from the browser (`Intl.NumberFormat(undefined, { useGrouping: true, maximumFractionDigits: 20 })` applied to the stored decimal string, so no trailing zeros are added and nothing is rounded). The `fx` bar and CSV always show the raw stored value (`12000.5`).
- **Dates** display as **ISO `YYYY-MM-DD`** everywhere: grid, card, footer, share page and CSV.
- **There are no per-column display formats in v1** (no decimals, currency, percent, thousands toggle or date style). The `Decimals` option is out as well (Athena call 11).

---

## 6. Formulas (L1–L4)

### 6.1 Model

- A column MAY carry **one** formula (`sheet_columns.formula`). It is evaluated **server-side, once per row**, and the result is **stored as that row's cell value** (`sheet_cells.value_text`). So FTS5, CSV export, `/share.php`, proposals, the companion and agents all read plain values.
- A formula refers only to **other columns of the same row**. There are **no** A1 references, ranges, cross-row references, cross-table references, volatile functions (`TODAY`, `NOW`, `RAND`) or user-defined functions.
- **A1 stays the address system** (name box, column letters, row numbers) **and never appears inside a formula.**
- A formula column's **result type** is its `col_type`: `number` (default), `text`, `date` or `checkbox`. **Never `single_select`.**

### 6.2 Syntax (exact)

```
formula     := "=" ws expr
expr        := compare
compare     := concat ( cmp-op concat )?            ; non-associative: a < b < c is a syntax error
concat      := additive ( "&" additive )*
additive    := term ( ("+" | "-") term )*
term        := unary ( ("*" | "/") unary )*
unary       := "-" unary | primary
primary     := number | text | boolean | column-ref | call | "(" expr ")"
call        := FUNC "(" ( expr ( "," expr )* )? ")"
column-ref  := "[" name "]"                         ; "]" inside a name is written "]]"
number      := digits ( "." digits )?               ; "." is the decimal point; no grouping, no exponent
text        := '"' ( any char except '"' | '""' )* '"'
boolean     := TRUE | FALSE
cmp-op      := "=" | "<>" | "<" | ">" | "<=" | ">="
FUNC        := SUM | MIN | MAX | AVERAGE | COUNT | ROUND | IF | AND | OR | CONCAT
```

- **Operators:** `+ − × ÷` are typed `+ - * /`. The editor also accepts `× ÷ −` and normalizes them to ASCII. **Comparisons** are `= ≠ < > ≤ ≥`, typed `= <> < > <= >=`; `≠ ≤ ≥` and `!=` are accepted and normalized. **`&`** joins text. Precedence, lowest first: comparison · `&` · `+ -` · `* /` · unary `-`. `%`, `^` and every other operator are not in v1.
- Function and boolean names are **case-insensitive** and normalized to upper case. Whitespace is free.
- **Column references** match column names case-insensitively, and are **stored by column id** and **displayed by name**. **Renaming a column never breaks a formula.** P2-2 owns the stored token form (for example `[#88]`); it MUST be id-keyed, and the editor, the `fx` bar, History and the companion MUST always show names.
- **Length:** at most 2,000 characters (shipped `SHEETS_MAX_FORMULA_LENGTH`).

**Functions (exactly ten; arguments are expressions over the same row):**

| Function | Arguments | Result |
|---|---|---|
| `SUM(a, b, …)` | ≥ 1 numbers | Sum; empty cells are ignored |
| `MIN(a, b, …)` / `MAX(a, b, …)` | ≥ 1 numbers **or** ≥ 1 dates (not mixed) | Smallest / largest non-empty value; empty if all are empty |
| `AVERAGE(a, b, …)` | ≥ 1 numbers | Mean of the non-empty values; empty if all are empty |
| `COUNT(a, b, …)` | ≥ 1 values of any type | How many are non-empty (an unchecked checkbox counts as empty) |
| `ROUND(x [, digits])` | number, integer 0–10 (default 0) | Half away from zero |
| `IF(test, then [, else])` | checkbox/boolean, any, any (default `""`) | `then` or `else` |
| `AND(a, b, …)` / `OR(a, b, …)` | ≥ 1 checkbox/boolean values | Checkbox |
| `CONCAT(a, b, …)` | ≥ 1 values of any type | Text; identical to `a & b & …` |

**The hint's three patterns** (§5.7) are the user-facing summary: **math** (`= [Price] * [Qty]`), **join** (`= [First] & " " & [Last]`) and **check** (`= IF([Spent] > [Budget], "Over", "OK")`).

### 6.3 Types and values

| Value read from | As |
|---|---|
| Number column | Number (empty → **0** in `+ - * /`; ignored by `SUM MIN MAX AVERAGE`) |
| Date column | Date (empty → empty) |
| Checkbox column | Boolean (`'1'` → TRUE; `'0'` or `''` → FALSE); **TRUE = 1, FALSE = 0** in arithmetic |
| Text column | Text (empty → `""`) |
| Select column | Text: the option label |
| Another formula column | Its result type |

- **Arithmetic:** Number ⊕ Number → Number. **Date ± Number → Date** (days). **Date − Date → Number** (days). Text in arithmetic is an error ("Not a number: [Notes]"); text is **never** implicitly parsed as a number.
- **Comparisons** `= ≠ < > ≤ ≥` compare **numbers with numbers, dates with dates, text with text, and booleans with booleans**. They work **between columns and against literals** ("not for strings only"). Text compares **case-insensitively** (the same collation as sort). An ISO `"YYYY-MM-DD"` text literal compared with a Date is read as a date. An empty cell compares as `0` (Number), `""` (Text) or FALSE (Checkbox). For a Date, empty equals only empty, and every ordering comparison with an empty date is FALSE. Comparing different types is an error ("Can't compare Text with Number"). The result is a boolean.
- **`&` / `CONCAT`:** every operand becomes text. Numbers are written plain (stored precision, no grouping), dates as ISO, booleans as `TRUE` / `FALSE`, and empty as `""`.
- **Storing the result** in the column's result type: **Number** ← number or boolean (1/0) · **Text** ← anything, via the `&` rules · **Date** ← a date or an ISO text · **Checkbox** ← a boolean. Anything else is an error ("Result isn't a number", "Result isn't a date", "Result isn't TRUE or FALSE").
- Numbers are computed as decimals and stored with at most 14 fractional digits, trailing zeros trimmed (shipped `sheetsNormalizeCellValue` form). Division results are not otherwise rounded; use `ROUND`.

### 6.4 Evaluation and write rules

- **Recompute** happens server-side: for that row on every row save and accepted proposal; for every row of the table when a formula is created or changed, when a referenced column changes type, and after import, append, paste and restore. Renaming a column triggers no recompute (references are id-keyed). Formula columns may use other formula columns. Evaluation follows dependency order, and **a cycle is rejected at save** (§6.5).
- **Read-only everywhere:** formula cells cannot be written by the grid, the record card, paste (skipped, §5.5), clear and cut (skipped), CSV append (the column is listed as "computed — skipped"), the API (`422`) or proposals (`422` at the API). Agents see formula columns as read-only in the schema they read.
- **A formula change is structural:** it uses the workbook `version` and **cuts a revision first** (§8.1), because it rewrites a whole column.
- **Error cells** store an **empty** value, so CSV, FTS5 and `/share.php` see an empty cell. The admin UI shows `⚠` plus the message, which comes from the evaluator at read time. No error column is stored (no schema change).

### 6.5 Errors

**Rejected when the formula is saved** (one inline message in the popover or editor; the column is not saved):

| Case | Message (exact) |
|---|---|
| Syntax | "Missing ) at character 18" / "Unexpected "," at character 9" |
| A1 reference (`C7`, `A1:B3`, `$B$2`) | "Cell addresses like C7 can't be used in formulas — use [Column name]." |
| Unknown column | "Unknown column [Qty]" |
| Unknown function | "VLOOKUP isn't available. Formulas can use SUM, MIN, MAX, AVERAGE, COUNT, ROUND, IF, AND, OR and CONCAT." |
| Self-reference or cycle | "Price uses Total, which uses Price." |
| Static type error | "Can't compare Text with Number" (when it is knowable from the column types) |
| Result type Select | Not offered (§5.7) |
| Too long | "Formulas are limited to 2,000 characters." |

**Per-cell errors at evaluation** (`⚠` in the cell, message in the `fx` bar): "Division by zero" · "Not a number: [Notes]" · "Can't compare Text with Number" · "Result isn't a number" (or date, or TRUE or FALSE) · "[Amount] was deleted".

### 6.6 `Edit formula…`

The header menu item (and the `fx` bar's `Edit formula` link) opens the §5.7 formula disclosure for that column on its own: the formula input, the one-line hint, the Result type and **`Save formula`** (primary). Saving recomputes the column and cuts a revision first. **`Remove formula`** (text) turns it into a plain column of the same type, **keeping the current values** as ordinary editable values.

### 6.7 Footer aggregates (L4)

- One per column, chosen from the header `Footer ▸` menu: **None** (default) · **Sum** · **Count** · **Average** · **Min** · **Max**.
- **Valid per type:** Number (including Number formula columns): all five · Date: Count, Min, Max · Text, Select and Checkbox: Count. For Checkbox, Count counts **checked** boxes and is labelled `Checked`.
- **Computed over the rows currently shown**, which means every row matching the **personal filter**, on the server, not just the loaded window (§5.15). Count counts **non-empty** cells. Formula error cells are skipped, and the footer then shows `⚠ {n}` after the value with the title "{n} cells have formula errors".
- **Label:** `Sum 58,300`, or **`Sum · 17 rows 58,300`** while a filter is active.
- **Shared, not personal:** the choice is part of the table's design and is stored per column in `sheet_columns.options_json` (Athena accepted call 2; the encoding is follow-up B3). Changing it is a structural write using the workbook `version`.
- This is the everyday `SUM(D5:D13)` / `SUMIF` job with no syntax: filter to `Won`, read the Sum.

---

## 7. Import and export (L22)

### 7.1 Import screen (`/admin/import.php`)

- **Entry points:** Home `Import CSV` (**`mode=workbook`**, a new workbook) · tab `+ → Import CSV as new table` (**`mode=table`**) · tab `▾ → Import CSV into this table` (**`mode=append`**). Each leads to **one screen with one job and the primary `Import {n} rows`**. There is no wizard and no second step.
- **File:** the picker or drag-and-drop. **CSV and TSV only** (no XLSX or ODS). The screen shows the file name and the detected delimiter (`,` `;` `Tab`) and encoding (UTF-8 with or without BOM; anything else is read as Windows-1252 with a muted note "Read as Windows-1252"), each as an editable select. `First row is column names` is on by default.
- **Preview:** the first 20 rows in a scrollable table. **Above each column:** an editable **name**, a **type select pre-filled by detection**, `Skip` (checkbox), and an **issue line** in `--sheet-warn` when needed ("3 values aren't dates — they'll be left blank").
- **Detection:** numbers (plain or grouped) → Number · ISO dates → Date · `true/false/yes/no/x/✓/1/0` → Checkbox · **Text with ≤ 20 distinct non-empty values → Select, with those values listed as its options** (slots assigned in order of first appearance) · otherwise Text.
- **Ambiguous dates:** if any date column has values like `03/04/2026` that read both ways, the screen asks **one** question for the **whole file**: `Dates are: Month first | Day first` (no default; `Import` stays disabled until it is answered).
- **Append mode:** CSV headers map to existing columns by name (case-insensitive). Matched columns show the existing type (not editable). Unmatched headers are listed as `skipped — no column "{name}"`, and formula columns as `computed — skipped`. Append never creates columns or options; values that aren't options are left blank and counted on the issue line.
- **Cells beginning with `=`** import as **text**, never as formulas.
- **Cap: 10,000 data rows** (L14). A larger file is **refused whole**: "This file has 14,210 rows. Sheets imports up to 10,000 rows at a time." `Import` is disabled. Nothing is partly imported.
- **Every import cuts a revision first** ("Before import of deals.csv"). For `mode=workbook` the new workbook's first revision is the imported state. After import, the workbook opens on the imported table with a toast "Imported {n} rows · {m} values left blank" and `Undo` (Undo = restore the pre-import revision; for `mode=workbook`, Move to Trash).
- **No "Replace this table"** in v1. Import, then restore if it was wrong.

### 7.2 Date and type rules at import

Values that don't fit the chosen type are left **blank** and counted on the issue line; they are never coerced silently. Number values keep their stored precision. Checkbox maps to `'1'` / `'0'`.

### 7.3 Over-limit and error states

A malformed CSV (unbalanced quotes) shows the first bad line number: "Line 412 has an unclosed quote." `Import` is disabled. An empty file: "This file has no rows."

### 7.4 Export (`/admin/export.php`)

- **`Export CSV`** (tab `▾`): one click, no dialog. Exports **all rows in stored order and all columns in table order** (personal hides and sorts are ignored), with formula columns as values (errors empty).
- **`Export {n} shown rows`** (only while a filter is active): the current personal view, meaning the filtered rows in the current sort with the hidden columns omitted.
- **Format:** UTF-8 **with a BOM**, comma-separated, CRLF line ends, RFC 4180 quoting, and a header row of column names. Numbers are raw stored values (no grouping), dates ISO, checkboxes `TRUE` / `FALSE`, Select values their label. `Content-Disposition: attachment; filename="{workbook-slug}-{table-slug}.csv"`.
- **CSV-injection guard (verbatim lock):** any **Text or Select value, and any column name,** that begins with `=`, `+`, `-`, `@`, Tab or CR is prefixed with `'`. Number cells are emitted as plain numbers: a valid negative number is not escaped.

---

## 8. Revisions and History (L8, L9)

### 8.1 When a revision is cut

A revision is an immutable `sheet_revisions` row (shipped). Restore always creates a new version. Revisions are cut:

1. **At session end:** when an editor has made no edit for **5 minutes**, or on `pagehide`, **if** the workbook has row writes newer than its latest revision. Change summary: "Edited {n} cells in {table}" (or "…in {n} tables").
2. **Before every risky operation**, if row writes exist since the latest revision (otherwise the latest revision already is the "before"): **import** (all modes), **column delete**, **type change**, **formula create/change**, **option removal that clears cells**, **table delete**, **restore**, **multi-row delete**, a **paste, cut or clear changing > 20 existing cells**, and **before a `full_manage` agent's first direct write** in a session (§11). Summary: "Before {operation}".
3. **After each structural write** (shipped P1-3 behaviour: the post-change state).
4. **On each accepted proposal:** "Accepted {agent}'s proposal".
5. **On `⋯ → Name this version…`**, with the user's note as the summary.

Per-keystroke or per-cell revisions MUST NOT exist. History is a list of meaningful boundaries, not an activity log.

### 8.2 Snapshot size (Athena call 3)

- While a workbook's whole snapshot JSON is **under 4 MiB** (4,194,304 bytes), each revision stores the **whole workbook** in `snapshot_json` (shipped format `sanctum-sheets.workbook-snapshot/1`).
- **At or above 4 MiB**, revisions are stored **per table at the same boundaries**: the revision row still exists (one per version, `UNIQUE (workbook_id, version)`), and its `snapshot_json` holds the workbook's structure (tables, columns, order) plus **rows only for the tables that changed** since the previous revision. Unchanged tables are referenced to the latest revision that holds their rows. This is a new `format` string inside `snapshot_json`, with **no new columns** (follow-up B1).
- **Restore is whole-workbook only.** Restoring v{n} rebuilds every table as it was at v{n} (composing per-table snapshots when needed) and saves the result as v{current+1}. **Per-table restore MUST NOT exist.** The pre-restore revision (§8.1) makes it unnecessary.
- If one table alone exceeds the backend's per-snapshot ceiling (8 MiB, shipped), a risky operation on it is **refused**, never performed without a revision: "This table is too big to save a version of before {operation}. Export CSV first, or split the table." (`413 revision.snapshot_too_large`.)

### 8.3 `History` tab (second drawer tab)

- **List**, newest first: `v42 · You · 12 min ago`, then the change summary in quotes (muted), e.g. "Edited 14 cells in Deals". An `Agent` chip appears when `created_by` is an agent account, and a `Current` badge on the current version.
- **Selecting a version** shows the **cell diff from that version to current**:
  - **A summary line:** "3 rows added · 12 cells changed · 1 column renamed · 1 table deleted".
  - **Then `table.sheet-diff`** with the columns `Table · Row · Column · − before · + after`, and rows grouped by table.
  - **Row names (L9):** each row is named by its **first-column value as of that revision** (the selected, older side). A row added since then is named by its value on the newer side. An empty name shows `(blank)`. "First column" means the column with the lowest `sort_order` in that revision. Rows are **never** named by row number. If the diff itself changes the first column, that change appears as an ordinary line (`Name · − Acme · + Acme Corp`) under the row's old name.
  - **Structural lines** read in words: "+ column Weighted (formula)", "− table Notes (34 rows)", "Status: Text → Select".
  - It is clamped at **24 lines**, followed by `⤢ Full diff`.
- **`Restore as v{n+1}`** (`btn-outline`; no confirm; it cuts a revision first; Undo toast whose Undo restores the pre-restore revision). This is the only restore control. It restores the **whole workbook**.
- **`⤢ Full diff`** → `/admin/history.php?wb={id}&a={v}&b={current}`.

### 8.4 `history.php`

- A real table on top (`#` · Who · When · Summary · `Current`), with `A` / `B` radio columns to pick the pair. Below it, the full `table.sheet-diff`, unclamped and grouped by table with sticky group headers. Primary: **`Restore as v{n+1}`** for version A (hidden when A is current).
- The diff block reuses the Docs `.doc-diff` grammar in table form:

| `data-op` | Before cell | After cell | Glyph | Rail |
|---|---|---|---|---|
| `add` (row/column added) | empty | `--sheet-diff-add-fg` on `--sheet-diff-add-bg` | `+` | 3px `--sheet-diff-add-fg` |
| `del` (row/column removed) | `--sheet-diff-del-fg` on `--sheet-diff-del-bg` | empty | `−` | 3px `--sheet-diff-del-fg` |
| `chg` (value changed) | del colours | add colours | `−` / `+` | none |

Screen readers get visually hidden "before:" / "after:" prefixes. There is no word-level highlighting.

---

## 9. Proposals (`/admin/proposals.php`)

### 9.1 Page

- Header `Proposals` and a muted count. A single column, max-width 860px. Pending proposals sort **oldest first** (a queue).
- `?wb={id}` filters to one workbook and shows "Showing proposals for "{title}" · Show all".
- **Empty state:** "No proposals waiting. Agents' suggested changes show up here." with a link to **Agents**.
- A collapsed `Decided in the last 7 days` section lists `accepted`, `rejected` and `withdrawn` proposals read-only.

### 9.2 Card

```
┌──────────────────────────────────────────────────────────────────────────────────┐
┃ ± Cells · Scout [Agent] · 2 h ago                              based on row v7   │
┃ → Q4 pipeline / Deals · "Acme renewal"                                            │
┃ "Close date moved per the customer's email."                      ← rationale    │
┃ ┌──────────────┬──────────────────┬──────────────────┐                           │
┃ │ Close        │ − 2026-11-30     │ + 2026-12-15     │                           │
┃ │ Probability  │ − 0.6            │ + 0.8            │                           │
┃ └──────────────┴──────────────────┴──────────────────┘                           │
┃ [ Accept ]   Edit & Accept   Reject                                              │
└──────────────────────────────────────────────────────────────────────────────────┘
```

- **Types:** `cell_patch` → **`± Cells`**. `row_patch` with a `row_id` → **`± Row`**. `row_patch` without a `row_id` → **`＋ Row`** (a new row, whose values are listed as `+` lines). These are the only cards.
- **Header:** type · agent name + `Agent` chip · relative time · `based on row v{base_version}` (right, tabular-nums; omitted for `＋ Row`).
- **Target:** `→ {workbook} / {table} · "{first-column value}"` (for `＋ Row`: `→ {workbook} / {table} · new row`), linking to the workbook with that row selected.
- **Rationale:** one line, max 140 characters, full text in `title`; omitted when empty.
- **Diff:** `Column · − old · + new` in the §8.4 colours, clamped at 12 lines with `Show all {n}`.
- The card has a 3px solid `--sheet-proposal-rail` left rail. Cards are recognised by their type label and rail, never by colour alone.
- **No proposal markers on grid cells**, in any state (Cal 4a). Provenance lives on cards and History rows only.

### 9.3 Actions (one card at a time)

| Action | Style | Effect |
|---|---|---|
| **`Accept`** | `btn-primary` | Applies the patch (author = the human), recomputes formulas for the row, and cuts a revision "Accepted {agent}'s proposal". The card collapses. Undo toast (Undo restores the pre-accept revision). |
| `Edit & Accept` | `btn-outline` | Opens the workbook with the **record card** prefilled as an unsaved draft (§5.12). Its button reads **`Save & Accept`**. |
| `Reject` | text button | Rejects immediately. The Undo toast offers an optional one-line "Tell {agent} why" field (`review_note`). |

- **Stale guard:** when the row's current `version` ≠ `base_version`, or a target column was deleted or changed type (for `＋ Row`, only the column checks apply), the card shows `▲ Row changed since this proposal (v7 → v9)` (or `▲ Column Close was deleted`) in `--sheet-warn`, sets `data-stale="1"` and **disables `Accept`** (with a `title` explaining why). **`Edit & Accept` stays enabled.** The server always rechecks; a `409` updates the card in place.
- **Formula cells:** the API rejects proposals targeting them with `422` (B4), so such a card never exists.
- **Keyboard:** `J`/`K` move focus between cards; on the focused card only: `A` Accept, `E` Edit & Accept, `R` Reject.

### 9.4 No bulk anything (Athena call 7)

There MUST NOT be checkboxes, select-all, `Accept all`, `Reject all`, multi-select chords, or any endpoint that decides more than one proposal per request. **One proposal targets one row.** An agent adding 200 rows creates 200 cards, and **`max_proposals_per_hour` (default 20 per agent, §11) is the flood guard**. Above the limit the API returns `429 proposal.rate_limited`. A v2 "import proposal" (one card, one Accept, an N-line diff) is noted as the eventual shape and **not built** in v1.

### 9.5 Workbook banner

See §5.1 (`#sheet-proposals-banner`).

---

## 10. Shared right drawer (`#sheet-drawer`) — 3 tabs, hard cap (L15)

- One `offcanvas-end` element, `width: var(--sheet-drawer-w)` (420px); a full-height `offcanvas-bottom` sheet below 768px.
- **Exactly three tabs**, in order: **`Row` · `History` · `{SHEETS_COMPANION_NAME}`**. `Row` takes the slot that Docs gives to Comments. A fourth tab MUST NOT be added (no Comments, Proposals, Formula, Views, Activity or Share tab), even behind a flag.
- **There are no comments in Sheets v1**: no comment tab, threads, cell notes or comment API.
- On pages without a workbook, `Row` and `History` render `aria-disabled="true"` and the drawer opens on the companion tab.
- Elevation: `--sheet-shadow-md` **plus** `border-left: 2px solid var(--sheet-border-strong)` (brutalist has no shadows). `Esc` closes it and returns focus to the active cell.

| Trigger | Opens on |
|---|---|
| Gutter `⤢`, `Shift+Enter`, mobile second tap | `row` |
| `⧉` | last-used tab (default `row`) |
| `⋯ → History` | `history` |
| A row `409` banner's `Review` | `row`, on the conflicting row |
| The bubble (non-grid pages), `⧉` then the third tab, `/` outside the grid and inputs | companion |

---

## 11. Agents (`/admin/agents.php`) (L25, L10)

One row per agent account: an `Active` switch, the name, last activity, and a **3-segment control** (`btn-group` of radios) bound 1:1 to `agent_policies.level`. The sentence under it restates the selected level:

| Enum (API / DB) | UI label | Sentence (exact) | Proposals | Direct writes |
|---|---|---|---|---|
| `read_only` | **Read-only** | "Can read every workbook, change nothing." | no | no |
| `propose` *(default)* | **Propose** | "Can propose cell and row changes; nothing ships without a human yes." | yes | no |
| `full_manage` | **Full control** | "Can create, edit and save directly." | yes | yes |

- Every new agent defaults to **`propose`**. There are exactly three levels.
- The first time `Full control` is chosen for an agent, a confirm modal says: "This agent will change your tables without asking. A version is saved before its first change, so you can restore." (§8.1 item 2).
- **`Scope ▾`** (collapsed): `Max proposals per hour` (a number, **default 20**, min 1, max 1,000; `max_proposals_per_hour`) and `May create share links` (a switch, `allow_public_share`). The screen edits the agent's all-workbooks policy (`workbook_id IS NULL`). Per-workbook overrides are API-only in v1; when they exist, the row shows a muted "+{n} workbook overrides" line.
- Saving is explicit (**`Save policy`**, per row) and audit-logged. Below 768px the segments render as a vertical radio list with the same labels and sentences.

---

## 12. Settings (`/admin/settings.php`)

Real links in `nav-tabs` (`aria-current="page"` on the active one): `Appearance` → `?tab=appearance` (default) · `Share Links` → `?tab=share` · `Webhooks` → `?tab=webhooks`.

| Tab | Contents |
|---|---|
| **Appearance** | 4 skin cards, each with a live mini-preview: a header row with letters and type glyphs, two grid rows with one option chip and one number, an active-cell outline, a footer `Sum`, and one `+` and one `−` diff cell. It saves `users.skin_slug`. Admins also see the site default. |
| **Share Links** | A table of workbooks with an active share link: title · expires (`Never` / date) · `Copy link` · `Turn off` (confirm). Plus **Public page accent** (`app_settings['share_accent']`, default `#0047ff`); Save MUST reject values below 4.5:1 against `#ffffff` with an inline error. |
| **Webhooks** | The Docs §9 pattern: URL, events, an Active switch, a secret shown **once** on create, `Send test`, and a last-delivery pill. Event names follow the API slice. |

There is no Import/Export tab, no formula settings and no number-format defaults.

---

## 13. Public share page (`/share.php?token=…`) (L11)

### 13.1 Creating a link

The workbook header **`Share`** opens a modal (which sets overlay state):

- **No link yet:** expiry `Never · 7 days · 30 days` (segmented), then **`Create link`**.
- **Link exists:** the URL (read-only input) + **`Copy link`**, the expiry line, and `Turn off link` (text, confirm).
- One link per workbook (`workbooks.share_token`, `share_expires_at`). Agents may create links only when `allow_public_share = 1`.
- **The modal states, in this order:**
  1. "Anyone with the link sees the current version of every table."
  2. **"Everyone with the link sees every column."** (Athena's sentence, verbatim; "every column" in bold), followed in muted text by "Hiding a column only hides it for you."
  3. "Proposals and history are never shared."

### 13.2 Page

- **Neutral, never the admin skin.** No `data-skin-comp`, skin CSS, skin fonts, companion bubble, nav, proposals, history, Agent chips, version numbers, author names, lease state, formulas or error messages. Root exactly:
  `<html lang="en" data-bs-theme="light" style="--share-accent:#0047ff">`
- **Stylesheet:** `assets/share.css` only (on Bootstrap), with the tokens in §16.6. Typography uses system stacks only. Body `1rem / 1.5`, and the table `.9375rem`, `tabular-nums` for numbers.
- **Layout** (a centered card, `max-width: min(1200px, 100%)`, padding `clamp(16px, 4vw, 40px)`): workbook title `h1` · "Updated {date}" (muted) · **table tabs as links** (`?t={slug}`, the active one with weight 600 and a 3px `--share-accent` bottom rail) · a **read-only HTML `<table>`** inside its own horizontal scroll box, with a **sticky header row** on `--share-bg` and a muted **row-number** column · the footer.
- **Content:** all columns in table order (**personal hides are never applied**), rows in **stored order**, values displayed as in §5.16, checkboxes as `✓` / blank with visually hidden "Yes" / "No", Select values as chips (`--share-chip-{slot}` fill, a 1px `--share-chip-rail-{slot}` border, `--share-text` text), and formula columns as plain values (errors as empty).
- **Click-to-sort:** each header is a `<button>` that sorts the **rendered rows** client-side (asc → desc → stored order), with `aria-sort`. It is never persisted, and there is no filter builder.
- **Row cap:** the server renders at most **1,000 rows** per table. Above that, a muted line above the table reads "Showing 1,000 of 4,210 rows · `Download CSV`".
- **Footer:** **`Download CSV`** (the current table; the same file and injection guard as admin `Export CSV`) on the left, and "Shared with Sanctum Sheets" (muted) on the right.
- **Raw download:** `&format=csv` → `200`, `text/csv; charset=utf-8`, `attachment; filename="{workbook-slug}-{table-slug}.csv"`.
- **Current version always.** There is no version pinning; `Download CSV` is the way to keep a frozen copy.
- **Identical 404** for unknown, expired, turned-off and trashed tokens: the same body, "This link isn't available. It may have expired or been turned off."
- **Headers:** `X-Robots-Tag: noindex, nofollow` + `<meta name="robots" content="noindex">`, `Referrer-Policy: no-referrer`, `Cache-Control: private, no-store`.
- **Print CSS:** Docs §11 rules (2cm margins, chrome hidden, `#000` on `#fff`, 10pt for the table, the header row repeated via `thead { display: table-header-group }`, `tr { break-inside: avoid }`).

---

## 14. Companion (L16)

- **Name:** `SHEETS_COMPANION_NAME` (config/env; shipped default **`Companion`**). It is a placeholder label, not a character: no avatar, persona copy, voice or backstory. Visible label `Ask {name}`; `aria-label="Ask {name}"` on the bubble; drawer tab label `{name}`; companion page `<title>` `Ask {name} · Sheets`. **Markup and CSS MUST NOT hard-code the name** (not even the default); selectors use `data-tab="companion"` and `.sheet-companion-*`.
- **Enabled only when `SHEETS_COMPANION_ENABLED` is true (shipped default: false).** When it is false, there is no bubble, the drawer's third tab renders `aria-disabled="true"` with the text "Companion is off", and `/admin/companion.php` 404s. The 3-tab structure never changes.
- **Bubble:** `button.sheet-companion-bubble`, 56px, fixed bottom-right (§3 positions), on **Home, Proposals, Agents and Settings** only. It is hidden by `data-sheet-overlay="open"` **and** by `data-sheet-mode="grid"` (§2.2), and never appears on `/share.php` or `companion.php`. `data-attention="1"` shows a small `--sheet-danger` dot for an unseen reply, with no animation.
- **On the workbook page** the companion is the drawer's **third tab** (`⧉`, then the tab). **There is no `/` shortcut while the grid has focus**, because `/` is typed into cells.
- **Context:** `#sheet-main[data-companion-context]` (§2.3) is read on send, and **never includes cell content**. `⤢ Expand` → `/admin/companion.php?ctx=` (URL-encoded context).
- **Companion page:** a centered chat column (max-width 760px), the same skin and nav, no bubble, no bottom bar.
- **Trust boundary:** the companion acts under its own agent account and policy (default `propose`). A change it wants becomes a proposal, and its reply shows `± Cells sent to Proposals → Review`. It never edits the open workbook unless its policy is `full_manage`. The server never calls an LLM (pull bridge, Arch).

---

## 15. Search — `#cmdk-modal` (L23)

- One Bootstrap modal (it sets overlay state), opened by `⌘/Ctrl+K` everywhere (**including while a cell is being edited**; the edit is committed first), by the top-bar `Search ⌘K` button and by the mobile `⌕`. It is full-screen below 768px.
- FTS5 over `sheets_fts(workbook_title, table_name, cell_text)`, debounced 120ms. **Trashed workbooks are excluded.**
- **Results, in groups:**
  1. **Workbooks:** title with `<mark>`, then `{n} tables · updated {ago}`.
  2. **Rows:** `{workbook} / {table}` (muted), then the **first-column value** and a one-line snippet of the matching cell (`{Column}: …<mark>…</mark>…`). **Opening one** goes to the workbook and table, selects that row's matching cell and scrolls to it. **If the current personal filter hides the row, the filter is cleared** and a toast says "Filter cleared to show "{row name}"" with `Undo` (Undo restores the filter; the row then stays visible under the no-jump rule, §5.9).
  3. **Actions:** `New workbook "{query}"` · `Import CSV` · `Go to Proposals`.
- On the workbook page a **`This workbook | All sheets`** chip appears (default `This workbook`).
- `↑`/`↓` move, `Enter` opens, `⌘/Ctrl+Enter` creates a new workbook titled with the query. `listbox` / `option` ARIA with `aria-activedescendant`.
- **No `/admin/search.php` and no in-table find bar** in v1.

---

## 16. Four-skin token contract (`--sheet-*`) (L13, L24)

Sheets component CSS MAY reference only `--sheet-*` tokens (and `--share-*` on `/share.php`). A hard-coded colour in component CSS fails review. Each `public/assets/skins/<slug>.css` declares every token under `html[data-skin-comp="<slug>"]`.

### 16.1 Base tokens (1:1 from Docs `--doc-*` §13.1)

| Token | `hey` | `ledger` | `brutalist` | `obsidian` |
|---|---|---|---|---|
| `--sheet-bg-app` | `#e9edf3` | `#faf6ef` | `#d8d8d6` | `#0a0b0f` |
| `--sheet-bg-surface` | `#ffffff` | `#fffdf8` | `#ececea` | `#14161c` |
| `--sheet-bg-soft` | `#ffffff` | `#f5f0e6` | `#cfcfcf` | `#101218` |
| `--sheet-bg-elevated` | `#ffffff` | `#fffdf8` | `#f2f2f0` | `#1a1d24` |
| `--sheet-bg-input` | `#ffffff` | `#ffffff` | `#ffffff` | `#0d1117` |
| `--sheet-border-subtle` | `#000000` | `rgba(26,24,20,.14)` | `#000000` | `rgba(242,235,227,.10)` |
| `--sheet-border-strong` | `#000000` | `rgba(26,24,20,.28)` | `#000000` | `rgba(242,235,227,.20)` |
| `--sheet-text-primary` | `#000000` | `#1a1814` | `#000000` | `#f2ebe3` |
| `--sheet-text-secondary` | `#111111` | `#3d3830` | `#111111` | `#cfc5b8` |
| `--sheet-text-muted` | `#444444` | `#6b6458` | `#333333` | `#8f877c` |
| `--sheet-accent` | `#0047ff` | `#1a1814` | `#000000` | `#e8a838` |
| `--sheet-accent-soft` | `#e8f0ff` | `#efe9dc` | `#c8c8c6` | `rgba(232,168,56,.12)` |
| `--sheet-accent-hover` | `#0036cc` | `#000000` | `#000000` | `#f0b84a` |
| `--sheet-on-accent` | `#ffffff` | `#fffdf8` | `#ffffff` | `#0a0b0f` |
| `--sheet-shadow-sm` | `2px 2px 0 rgba(0,0,0,.12)` | `0 1px 2px rgba(26,24,20,.08), 0 5px 14px rgba(26,24,20,.05)` | `none` | `0 1px 2px rgba(0,0,0,.55), 0 7px 18px rgba(0,0,0,.28)` |
| `--sheet-shadow-md` | `3px 3px 0 rgba(0,0,0,.14)` | `0 2px 4px rgba(26,24,20,.1), 0 8px 20px rgba(26,24,20,.06)` | `none` | `0 12px 32px rgba(0,0,0,.55)` |
| `--sheet-radius` / `-sm` | `12px` / `8px` | `0` / `0` | `0` / `0` | `10px` / `8px` |

### 16.2 Ported Docs tokens (1:1 from Docs §13.2, one contrast fix)

| Token | `hey` | `ledger` | `brutalist` | `obsidian` |
|---|---|---|---|---|
| `--sheet-control-border` | `#000000` | `#8a8173` | `#000000` | `#7a7268` |
| `--sheet-focus-ring` | `0 0 0 3px #e8f0ff, 0 0 0 5px #0047ff` | `0 0 0 2px #1a1814` | `outline: 3px solid #000000` (offset 2px) | `0 0 0 2px #e8a838` (solid) |
| `--sheet-link` | `#0047ff` | `#2b4c7e` | `#0033cc` | `#8fb3e8` |
| `--sheet-row-selected-bg` | `#e8f0ff` | `#efe9dc` | `#c8c8c6` | **`#231f18`** (Docs `#2d281f`; §16.5 fix) |
| `--sheet-mark-bg` | `#fff1a8` | `#f1e2a6` | `#ffe500` | `#544224` |
| `--sheet-code-bg` | `#f3f5f8` | `#f5f0e6` | `#dcdcda` | `#0d1117` |
| `--sheet-ok` | `#0a7a3d` | `#2f5d3a` | `#006b2e` | `#6fcf8e` |
| `--sheet-warn` | `#8a5300` | `#7a5600` | `#8a3d00` | `#e0be7a` |
| `--sheet-danger` | `#c8102e` | `#9b1c1c` | `#b00000` | `#ff6b6b` |
| `--sheet-proposal-rail` | `#0047ff` | `#2b4c7e` | `#000000` | `#e8a838` |
| `--sheet-diff-add-bg` | `#e6f4ea` | `#e9efe1` | `#c9e8d2` | `#16291e` |
| `--sheet-diff-add-fg` | `#0a5c2e` | `#2f5d3a` | `#004d21` | `#8fe0a8` |
| `--sheet-diff-del-bg` | `#fde8ea` | `#f5e4e1` | `#f2c9c9` | `#2e1719` |
| `--sheet-diff-del-fg` | `#a10e25` | `#8a1a1a` | `#8f0000` | `#ff9a9a` |
| `--sheet-mono` | `"IBM Plex Mono", ui-monospace, SFMono-Regular, Menlo, Consolas, monospace` (all skins) | same | same | same |

Not ported (no Sheets concept): `--doc-body-font`, `--doc-body-size/-leading`, `--doc-source-*`, `--doc-measure`, `--doc-contents-w`, `--doc-rail-w`, `--doc-strip-w`, `--doc-diff-hunk-*`.

### 16.3 Sheets-only tokens

| Token | `hey` | `ledger` | `brutalist` | `obsidian` | Use |
|---|---|---|---|---|---|
| `--sheet-grid-font` (L13) | `"IBM Plex Sans", system-ui, sans-serif` | `"IBM Plex Sans", system-ui, sans-serif` | `"IBM Plex Mono", ui-monospace, monospace` | `"Source Sans 3", system-ui, sans-serif` | Cells, headers, footer, tabs, record-card inputs |
| `--sheet-grid-size` | `.875rem` | `.875rem` | `.8125rem` | `.875rem` | Cell text |
| `--sheet-grid-line` | `#858585` | `#8a8173` | `#666664` | `#7a7268` | 1px cell boundaries |
| `--sheet-header-bg` | `#f3f5f8` | `#f5f0e6` | `#dcdcda` | `#1a1d24` | Column header row |
| `--sheet-gutter-bg` | `var(--sheet-header-bg)` | same | same | same | Row-number gutter, tab strip |
| `--sheet-range-bg` | `var(--sheet-row-selected-bg)` | same | same | same | Selected range; the active cell's letter and number |
| `--sheet-cell-active` | `#0047ff` | `#1a1814` | `#000000` | `#e8a838` | 2px active-cell outline (`outline-offset: -2px`), 1px range border |
| `--sheet-opt-1 … -6` | = `--cal-ev-1 … -6` (§16.4) | | | | Option chip slots |
| `--sheet-opt-fill-pct` | `14%` | `12%` | `18%` | `24%` | Chip fill (= `--cal-ev-fill-pct`) |

**All skins:** `--sheet-row-h: 32px` (`44px` below 768px) · `--sheet-header-h: 36px` · `--sheet-col-w: 160px` (min `64px`, max `480px`) · `--sheet-gutter-w: 48px` · `--sheet-toolbar-h: 40px` · `--sheet-footer-h: 32px` · `--sheet-tabs-h: 40px` · `--sheet-drawer-w: 420px` · `--sheet-bottom-bar-h: 56px`.

- **Grid typography:** `font-family: var(--sheet-grid-font)`, `font-size: var(--sheet-grid-size)`, `line-height: calc(var(--sheet-row-h) - 2px)`, `font-variant-numeric: tabular-nums` on Number and Date cells and on the footer. **Ledger's Crimson Pro is never used in cells, headers, the footer or tabs** (Athena call 12); it stays on page titles and prose. Brutalist's display face is never used in the grid, and the grid is never `text-transform: uppercase`.
- **Font loading:** fonts load only for the active skin, plus IBM Plex Mono (`--sheet-mono`), plus **IBM Plex Sans for `ledger`** (its grid font). `/share.php` loads no skin fonts.
- **Active cell:** a 2px `--sheet-cell-active` outline **plus** the name box address **plus** the bold letter and number on `--sheet-range-bg`. It is never shown by colour alone.

### 16.4 Option palette `--sheet-opt-1 … -6` (= Cal §10.3, exact hex)

| Slot | `hey` | `ledger` | `brutalist` | `obsidian` |
|---|---|---|---|---|
| `--sheet-opt-1` | `#0047ff` blue | `#2b4c7e` ink-blue | `#0033cc` blue | `#8fb3e8` blue |
| `--sheet-opt-2` | `#d1242f` red | `#7a2840` claret | `#d40000` red | `#e8949a` rose |
| `--sheet-opt-3` | `#16804f` green | `#4a6b3a` moss | `#007a33` green | `#8fcfa6` green |
| `--sheet-opt-4` | `#b35c00` amber | `#8a6200` ochre | `#b34700` orange | `#e0be7a` amber |
| `--sheet-opt-5` | `#6e3ad6` violet | `#6b3a5e` plum | `#7a00cc` violet | `#b9a2e3` lavender |
| `--sheet-opt-6` | `#00777a` teal | `#4a5866` slate | `#006b75` teal | `#86c9c4` teal |

Options store a **slot** (1–6), never a hex (shipped). The swatch picker shows exactly these 6 swatches.

### 16.5 Contrast (WCAG 2.x)

Computed with the **same WCAG 2.x formula as Docs §13.4**: sRGB linearization (`c ≤ 0.03928 ? c/12.92 : ((c+0.055)/1.055)^2.4`), `L = 0.2126R + 0.7152G + 0.0722B`, and ratio `(L1+.05)/(L2+.05)`, over the exact hex values in §16.1–16.4 and §16.6. The numbers came from a one-off python3 stdlib script during P0-3, which was not committed. Chip tints are `color-mix(in srgb, slot pct, surface)`, **rounded to hex** before measuring (so hey `opt-1` reads 16.66 here vs 16.70 in Cal §10.4, which measured unrounded). Targets: **text ≥ 4.5:1**; **UI boundaries, focus indicators and meaningful rails ≥ 3:1**. Rows identical to Docs §13.4 were recomputed and match.

**Token changed for contrast (rule: change the token, not the target):**

| Token | Was (1:1 port) | Now | Failing pair | Before → after |
|---|---|---|---|---|
| obsidian `--sheet-row-selected-bg` | `#2d281f` | **`#231f18`** | `text-muted` / `row-selected-bg` (`≠ filter` tag, row number in a selected range) | **4.13 → 4.63** |

`--sheet-grid-line` is new, so no ported value changed. Values were chosen so that every skin reaches ≥ 3:1 on the surface, header and selected backgrounds; ledger and obsidian reuse their `--sheet-control-border`.

**Text (≥ 4.5:1)**

| Pair (where used) | `hey` | `ledger` | `brutalist` | `obsidian` |
|---|---|---|---|---|
| `text-primary` / `bg-surface` (cells, page text) | 21.00 | 17.44 | 17.75 | 15.30 |
| `text-primary` / `bg-app` | 17.87 | 16.45 | 14.71 | 16.64 |
| `text-primary` / `bg-soft` (409 banners) | 21.00 | 15.61 | 13.48 | 15.84 |
| `text-primary` / `bg-elevated` (drawer, record card) | 21.00 | 17.44 | 18.73 | 14.27 |
| `text-primary` / `bg-input` (cell editor, `fx` bar, inputs) | 21.00 | 17.73 | 21.00 | 16.01 |
| `text-primary` / `header-bg` (column names, active tab) | 19.23 | 15.61 | 15.29 | 14.27 |
| `text-primary` / `range-bg` = `row-selected-bg` (selected range, active letter/number) | 18.34 | 14.65 | 12.53 | 13.87 |
| `text-primary` / `mark-bg` (search highlight) | 18.40 | 13.65 | 16.46 | 8.14 |
| `text-secondary` / `bg-surface` (lease line, Agent chip) | 18.88 | 11.43 | 15.96 | 10.62 |
| `text-secondary` / `bg-soft` (proposals banner) | 18.88 | 10.23 | 12.12 | 10.99 |
| `text-muted` / `bg-surface` (save state, `≠ filter`, formula hint) | 9.74 | 5.76 | 10.68 | 5.10 |
| `text-muted` / `bg-app` | 8.29 | 5.43 | 8.85 | 5.55 |
| `text-muted` / `bg-elevated` (drawer meta, card `hidden in your view`) | 9.74 | 5.76 | 11.27 | **4.76** |
| `text-muted` / `bg-input` (`fx` placeholder) | 9.74 | 5.85 | 12.63 | 5.34 |
| `text-muted` / `header-bg` (column letters, row numbers, type glyphs, inactive tabs, footer labels) | 8.92 | 5.15 | 9.20 | **4.76** |
| `text-muted` / `range-bg` (`≠ filter`, row number inside a range) | 8.51 | 4.84 | 7.54 | 4.63 *(was 4.13)* |
| `link` / `bg-surface` | 6.28 | 8.47 | 7.57 | 8.42 |
| `link` / `bg-elevated` (drawer links) | 6.28 | 8.47 | 7.99 | 7.86 |
| `on-accent` / `accent` (primary buttons, nav badge) | 6.28 | 17.44 | 21.00 | 9.45 |
| `ok` / `bg-surface` | 5.43 | 7.52 | 5.65 | 9.47 |
| `warn` / `bg-surface` (`⚠` formula error, stale line, formula validation) | 6.33 | 6.54 | 6.46 | 10.17 |
| `warn` / `range-bg` (`⚠` in a selected cell) | 5.53 | 5.50 | **4.56** | 9.23 |
| `warn` / `bg-soft` (`⚠` in 409 banner) | 6.33 | 5.85 | 4.90 | 10.53 |
| `danger` / `bg-surface` (`Delete column`, `Delete forever`) | 5.88 | 8.02 | 6.24 | 6.52 |
| `diff-add-fg` / `diff-add-bg` (cell diff `+`) | 7.16 | 6.51 | 7.66 | 9.78 |
| `diff-del-fg` / `diff-del-bg` (cell diff `−`) | 6.87 | 7.61 | 6.45 | 8.25 |

**Option chips** (`text-primary` on the chip tint ≥ 4.5; the slot border vs `bg-surface` and vs `range-bg` ≥ 3)

| Skin | Slot | Hex | Tint | Text / tint | Border / surface | Border / range |
|---|---|---|---|---|---|---|
| hey | opt-1 | `#0047ff` | `#dbe5ff` | 16.66 | 6.28 | 5.48 |
| hey | opt-2 | `#d1242f` | `#f9e0e2` | 16.79 | 5.24 | 4.58 |
| hey | opt-3 | `#16804f` | `#deede6` | 17.36 | 4.96 | 4.33 |
| hey | opt-4 | `#b35c00` | `#f4e8db` | 17.41 | 4.72 | 4.12 |
| hey | opt-5 | `#6e3ad6` | `#ebe3f9` | 16.89 | 6.48 | 5.66 |
| hey | opt-6 | `#00777a` | `#dbecec` | 17.22 | 5.36 | 4.68 |
| ledger | opt-1 | `#2b4c7e` | `#e6e8e9` | 14.42 | 8.47 | 7.12 |
| ledger | opt-2 | `#7a2840` | `#efe3e2` | 14.14 | 9.37 | 7.87 |
| ledger | opt-3 | `#4a6b3a` | `#e9ebe1` | 14.72 | 5.98 | 5.02 |
| ledger | opt-4 | `#8a6200` | `#f1eada` | 14.79 | 5.40 | 4.54 |
| ledger | opt-5 | `#6b3a5e` | `#ede6e6` | 14.40 | 8.64 | 7.26 |
| ledger | opt-6 | `#4a5866` | `#e9e9e6` | 14.57 | 7.18 | 6.03 |
| brutalist | opt-1 | `#0033cc` | `#c2cbe5` | 12.97 | 7.57 | 5.34 |
| brutalist | opt-2 | `#d40000` | `#e8c2c0` | 12.91 | 4.67 | 3.30 |
| brutalist | opt-3 | `#007a33` | `#c2d7c9` | 13.86 | 4.63 | **3.27** |
| brutalist | opt-4 | `#b34700` | `#e2cec0` | 13.82 | 4.65 | 3.28 |
| brutalist | opt-5 | `#7a00cc` | `#d7c2e5` | 12.74 | 6.58 | 4.64 |
| brutalist | opt-6 | `#006b75` | `#c2d5d5` | 13.77 | 5.28 | 3.73 |
| obsidian | opt-1 | `#8fb3e8` | `#323c4d` | 9.41 | 8.42 | 7.64 |
| obsidian | opt-2 | `#e8949a` | `#47343a` | 9.76 | 7.87 | 7.13 |
| obsidian | opt-3 | `#8fcfa6` | `#32423d` | **8.96** | 10.03 | 9.09 |
| obsidian | opt-4 | `#e0be7a` | `#453e33` | **8.93** | 10.17 | 9.23 |
| obsidian | opt-5 | `#b9a2e3` | `#3c384c` | 9.54 | 8.04 | 7.29 |
| obsidian | opt-6 | `#86c9c4` | `#2f4144` | 9.06 | 9.61 | 8.72 |

**UI components (≥ 3:1)**

| Pair (where used) | `hey` | `ledger` | `brutalist` | `obsidian` |
|---|---|---|---|---|
| `grid-line` / `bg-surface` (cell boundaries) | 3.69 | 3.78 | 4.86 | 3.82 |
| `grid-line` / `header-bg` (header and gutter boundaries) | 3.38 | 3.38 | 4.19 | 3.56 |
| `grid-line` / `range-bg` (boundaries inside a selected range) | 3.22 | **3.17** | 3.43 | 3.46 |
| `cell-active` / `bg-surface` (active-cell outline) | 6.28 | 17.44 | 17.75 | 8.69 |
| `cell-active` / `range-bg` (active cell inside a range; range border) | 5.48 | 14.65 | 12.53 | 7.88 |
| `cell-active` / `header-bg` (outline next to header or gutter) | 5.75 | 15.61 | 15.29 | 8.10 |
| `control-border` / `bg-surface` (inputs, segments, Agent chip) | 21.00 | 3.78 | 17.75 | 3.82 |
| `control-border` / `bg-input` | 21.00 | 3.84 | 21.00 | 4.00 |
| `control-border` / `bg-soft` | 21.00 | 3.38 | 13.48 | 3.95 |
| `control-border` / `bg-elevated` (record-card inputs) | 21.00 | 3.78 | 18.73 | 3.56 |
| focus-ring colour / `bg-surface` | 6.28 | 17.44 | 17.75 | 8.69 |
| `accent` / `bg-surface` (active nav) | 6.28 | 17.44 | 17.75 | 8.69 |
| `accent` / `header-bg` (active table-tab 3px rail) | 5.75 | 15.61 | 15.29 | 8.10 |
| `accent` / `bg-elevated` (active drawer tab) | 6.28 | 17.44 | 18.73 | 8.10 |
| `proposal-rail` / `bg-surface` | 6.28 | 8.47 | 17.75 | 8.69 |
| `warn` / `bg-surface` (409 row outline, unsaved-cell outline) | 6.33 | 6.54 | 6.46 | 10.17 |
| `diff-add-fg` rail / `bg-surface` | 8.13 | 7.52 | 8.52 | 11.54 |
| `diff-del-fg` rail / `bg-surface` | 8.06 | 9.21 | 8.19 | 8.90 |

**Minimums:** text **4.56:1** (`warn` on brutalist `range-bg`); muted text 4.63:1 (obsidian `range-bg`, after the fix); chip text 8.93:1; UI **3.17:1** (`grid-line` on ledger `range-bg`). **Every listed pair passes its target.**

**Not covered by this table, and therefore not claimed:**

- `--sheet-border-subtle` / `--sheet-border-strong` in `ledger` and `obsidian` are below 3:1 by design (hairline page dividers, as in Docs §13.4). They MUST NOT be the only boundary of a control, a grid cell or a drawer tab; those use `--sheet-control-border`, `--sheet-grid-line` or `--sheet-cell-active`.
- The `--sheet-range-bg` fill against `--sheet-bg-surface` (obsidian 1.10:1). The fill is **not** the selection indicator; the 1px `--sheet-cell-active` range border and the bold header letters/numbers are.
- User-chosen `--share-accent` values other than the default (guarded at save time, §12).

### 16.6 `/share.php` (`--share-*`)

Tokens: `--share-accent` (default `#0047ff`) · `--share-bg: #f6f7f9` · `--share-surface: #ffffff` · `--share-text: #111418` · `--share-muted: #5b6470` · `--share-border: #e3e6ea` · `--share-radius: 12px` · and the fixed chip tints below (hey's palette at 14% on white, as precomputed hex, so the share page needs no `color-mix`).

| Token | Fill | Rail token / hex |
|---|---|---|
| `--share-chip-1` | `#dbe5ff` | `--share-chip-rail-1` `#0047ff` |
| `--share-chip-2` | `#f9e0e2` | `--share-chip-rail-2` `#d1242f` |
| `--share-chip-3` | `#deede6` | `--share-chip-rail-3` `#16804f` |
| `--share-chip-4` | `#f4e8db` | `--share-chip-rail-4` `#b35c00` |
| `--share-chip-5` | `#ebe3f9` | `--share-chip-rail-5` `#6e3ad6` |
| `--share-chip-6` | `#dbecec` | `--share-chip-rail-6` `#00777a` |

| Pair | Ratio |
|---|---|
| `--share-text` / `--share-surface` (cells) | 18.47 |
| `--share-text` / `--share-bg` (sticky header) | 17.23 |
| `--share-muted` / `--share-surface` (row numbers, "Showing 1,000 of …") | 6.00 |
| `--share-muted` / `--share-bg` | 5.59 |
| `--share-accent` / `--share-surface` (links, active-tab rail, focus) | 6.28 |
| `--share-accent` / `--share-bg` | 5.86 |
| `--share-text` / `--share-chip-1…6` | 14.65 · 14.76 · 15.27 · 15.31 · 14.85 · 15.15 |
| `--share-chip-rail-1…6` / `--share-surface` | 6.28 · 5.24 · 4.96 · 4.72 · 6.48 · 5.36 |

The share table is non-interactive (read-only cells; only the sort buttons and links are controls), so its `--share-border` row separators are decorative hairlines and no ratio is claimed for them. The sort buttons' focus ring uses `--share-accent`.

**P5 MUST add `tools/contrast-check.php`** (PHP CLI, no Node, the Docs pattern). It parses the four skin files and `share.css`, recomputes every row in §16.5–16.6 (including the chip `color-mix` tints), and exits non-zero below target. The `share_accent` setting is validated with the same function.

### 16.7 Skin guardrails

Docs §13.5 applies with `--sheet-*` names:

- Never derive status, diff, chip or selection colours from `--sheet-accent` (ledger and brutalist accents are black).
- Brutalist display type goes only on `.page-header__title`: never on the grid, headers, footer, tabs, diffs or drawer, and never `text-transform: uppercase` there.
- HEY stamp frames (2px black border + offset shadow) go on cards, the drawer, modals and buttons. They are **never on cells, rows, headers, chips or tabs**.
- Brutalist layers always add `2px solid var(--sheet-border-strong)`.
- Obsidian gold is identity, never alarm (errors use `--sheet-warn` / `--sheet-danger`).
- `prefers-reduced-motion: reduce` disables drawer, toast, bubble and card-collapse transitions. There is no pulsing or bouncing anywhere, and nothing animates in the grid.

---

## 17. Keyboard (desktop)

**Global** (single-key shortcuts are ignored while typing **and while the grid has focus**, unless noted): `⌘/Ctrl+K` search (works everywhere, including cell editors) · `?` cheat-sheet modal · `N` new workbook (Home) · `G` then `S` Sheets home · `G` then `P` Proposals · `/` companion.
**Grid:** §5.4 navigation and editing · `⌘/Ctrl+C / X / V` · `Delete` clear · **`⌘/Ctrl+Z` undo · `⌘/Ctrl+Shift+Z` / `Ctrl+Y` redo** · `Shift+Enter` record card · `⌘/Ctrl+Enter` new row · `Alt+↓` on a header opens its `▾` menu · `Alt+←/→` on a header resizes. There are no single-letter shortcuts while the grid has focus, because printable keys type into cells.
**Record card:** `Enter` commits a field (`⌘/Ctrl+Enter` in a textarea) · `Alt+↑/↓` previous / next row · `Esc` closes.
**Proposals:** `J`/`K` focus · `A` Accept · `E` Edit & Accept · `R` Reject (focused card only).

Every shortcut decorates a visible control; none is the only way to do something (undo/redo have `↶ ↷`).

---

## 18. Out of v1 (L27)

CRDT, WebSockets, live cursors, presence avatars or counters · **A1 references inside formulas**, ranges, cross-row or cross-table references, array formulas, fill-down, volatile functions, any function beyond the ten in §6.2, Excel/Sheets formula parity · pivots, charts, Forms, dashboards, Files/Drive · Kanban, gallery, calendar or any non-grid view, saved named views, shared filters · cell formatting, number/date/currency/percent formats, the `Decimals` option, merge, conditional formatting, a ribbon or menu bar, freeze controls · row- or cell-level access rules · drag-reorder of rows or columns, manual row order · **comments of any kind** · a fourth drawer tab · in-grid AI assistant or floating agent chat · bulk proposal actions of any kind, an "import proposal" card (v2) · per-table restore · import "Replace this table", XLSX/ODS import or export · an in-table find bar, `/admin/search.php` · lease countdowns, lease banners, lease state outside `#sheet-lease-line` · version-pinned or multiple share links per workbook, share-page filtering · a named companion persona · wrapping or forking Grist, NocoDB or Baserow · hostname, deploy or `.htaccess` work.

---

## 19. Acceptance checklist (UI PR review)

- [ ] Top nav is exactly `Sheets | Proposals (n) | Agents | ⚙ Settings`, plus a `Search ⌘K` button. There are no Tables, History, Import, Trash or Shared items.
- [ ] `<html>` carries `data-skin-comp` and `data-bs-theme`. `body` carries `data-sheet-overlay` (open-count) and `data-sheet-mode`. `main#sheet-main` carries context JSON with exactly the §2.3 keys and no cell content, A1 addresses or names.
- [ ] Home is a workbook table with `+ New workbook` / `Import CSV`. `section#sheet-trash` exists only when a trashed workbook exists. A new workbook opens with `Table 1`, column `Name`, one row and A1 selected.
- [ ] The grid is editable on arrival, with no `Edit` button (§0.3). The lease is taken silently and shown only as "{name} is editing" to others. It never blocks, never counts down, and is never forced.
- [ ] The toolbar is one line: `↶ ↷` · name box · `fx` · `Filter · Sort · n hidden`. There is no ribbon, menu bar, formatting, merge or fill handle.
- [ ] The header shows a muted letter, a type glyph (`=` for formulas), the name and `▾`. Letters and row numbers are display positions and never stored.
- [ ] `⌘/Ctrl+Z` / `⌘/Ctrl+Shift+Z` undo and redo in-session cell edits, as a normal version-checked save. They refuse rather than overwrite another user's newer change.
- [ ] Paste fills shown rows, caps at 1,000 rows, skips formula cells with "{n} cells skipped — formula column", never shows a `422`, and cuts a revision first when > 20 existing cells change.
- [ ] Formulas accept exactly the §6.2 grammar and ten functions, reject A1 addresses with the §6.5 message, store references by column id, and show names. Formula cells are read-only everywhere and errors show `⚠` + message.
- [ ] The add-column popover has Name, a 5-type control and the formula disclosure with exactly the one-line hint.
- [ ] Footer aggregates are per column and shared, computed server-side over the filtered rows, and labelled `Sum · 17 rows` while filtered.
- [ ] Filter, sort (one key) and hide are personal (URL + `localStorage`). Edited non-matching rows stay with `≠ filter`. There are no saved views.
- [ ] Exactly one `#sheet-drawer` with exactly 3 tabs `Row · History · {name}`. There are no comments anywhere.
- [ ] History lists boundary revisions only. The diff names rows by first-column value as of that revision. Restore is whole-workbook only.
- [ ] Proposal cards render `± Cells` / `± Row` / `＋ Row` only. Stale disables `Accept` only, a live lease never disables anything, and there is no bulk UI or endpoint. The default `max_proposals_per_hour` is 20.
- [ ] Import is one screen with a type per column, one date-order question, ≤ 20 distinct → Select, `=` values as text, a revision first, and refusal above 10,000 rows. Export applies the injection guard.
- [ ] `/share.php` has no skin, history, proposals or bubble. It shows every column, caps at 1,000 rows with `Download CSV`, sorts locally, gives identical 404s and sends the §13.2 headers. The Share modal includes "Everyone with the link sees **every column**."
- [ ] No markup or CSS contains the companion's name. The label comes from `SHEETS_COMPANION_NAME` (default `Companion`), and nothing renders when `SHEETS_COMPANION_ENABLED` is false. The bubble never appears on grid pages.
- [ ] Cells use `--sheet-grid-font` (Plex Mono only in brutalist; never Crimson Pro). Chips use `--sheet-opt-{slot}` tints with primary text. Obsidian `--sheet-row-selected-bg` is `#231f18`.
- [ ] 0px horizontal overflow at 390×844 and 1280×800 in every skin (§3.1).
- [ ] `tools/contrast-check.php` passes every §16.5–16.6 row.
