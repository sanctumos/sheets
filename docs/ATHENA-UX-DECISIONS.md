# Sanctum Sheets — Athena UX Critique & Locked Calls (P0-3)

**Date:** 2026-12-21
**Reviewed:** `docs/UX-CANDIDATES.md` (P0-2, Tasks Doc #2076)
**Source of the critique:** Tasks card #8695, comments 15890–15894 (Broca reply). The scratch copy is `/root/sanctum-sheets-p0-scratch/p0-3-athena-critique.md`.
**Constraints:** Architecture Tasks Doc #2074 · Visionboard Tasks Doc #2075 · shipped P1-1 schema (`tools/migrations/001_initial.sql`) and config (`public/includes/config.php`) · shipped P1-3 workbook/table/row/revision code (`faacd50`)
**Output:** [`VISUAL-SPEC.md`](VISUAL-SPEC.md) (LOCKED)

This file records Athena's critique exactly as given, then the lock applied under Otto's P0-3 rules. **Athena's critique is the lock input:** where she accepted a candidate pick, that pick is locked; where she changed a call, her replacement is locked; where she added a rule, the rule is locked. Forks she did not name take the candidates' recommended pick, plus her related additions. **None of Athena's calls is overridden.** The only Otto lock outside her critique is the companion default, which she did not address (§3). Shipped-backend gaps are recorded in §4 as follow-ups and do not change any of her calls.

---

## 1. Athena's critique (verbatim)

> **ATHENA UX CRITIQUE — Sheets P0-2 (Doc #2076 / UX-CANDIDATES.md)**
>
> Overall: this is the strongest candidate set of the three suites so far — the sibling contracts are load-bearing and the deltas are each argued from a real difference (grid = always editing, no folders, two version levels). I accept nearly everything. Verdicts:
>
> **§4.1 Formula fork — LOCK C (hybrid), with one mandatory addition.**
>
> C is right for reasons beyond the table's own argument: fork #8 makes sort/filter *personal*, which means two users can look at the same table in different row orders — under A1 cell formulas, `B7` would literally be a different cell for each of them. A1-inside-formulas isn't just expensive here; it's incoherent with a personal-view product. Column formulas keyed by column id survive renames, the schema already has the slot, computed values keep FTS5/CSV/share/agents reading plain text, and the filter-aware footer covers the everyday "sum the visible rows" job with zero syntax. Lock the six constraints as written, plus:
>
> - **The function list as written makes `IF` unusable.** The allowed operators are `+ − × ÷` — there are no comparison operators, and IF without comparisons does nothing. Lock a minimal comparison set: `= ≠ < > ≤ ≥` plus `AND`, `OR`, and not for strings only — comparisons against literals and between columns. Alternatively drop IF from v1, but "flag rows over budget" is the single most-wanted spreadsheet behavior and I'd rather ship it than not. Also accept the offered additions: **COUNT and CONCAT (`&`) — yes, add both.** Nothing beyond that.
> - **Formula disclosure needs one inline hint** (one line, inside the add-column popover): the three allowed patterns with examples. That's the entire formula tutorial, and it fits.
>
> **Accepted as-is:** forks #1, #2, #3, #6, #7, #8, #9, #12, #13, #15, #16, #17, and calls 1, 2, 4, 5, 6, 8, 9, 11, 14, 15, 16. Specific things that deserve lock-verbatim: the `≠ filter` stay-visible tag on edited rows (call 8's cousin — rows must never jump while typing); the date-ambiguity single question at import; the CSV-injection guard; the FTS5 row-result clearing a personal filter with an Undo toast; the drawer staying at exactly 3 tabs with `Row` inheriting Docs' Comments slot; option chips reusing Calendar's six verified slots.
>
> **Changes (with replacements):**
>
> - **Call 3 — snapshot size guard needs a number, and I'd split it:** whole-workbook snapshots while `snapshot_json` stays under ~4 MB; beyond that, snapshots are taken **per table** at the same boundaries. Restore stays **whole-workbook only** (lock as recommended) — per-table restore is the beginning of partial-state confusion, and the pre-destructive-op revision makes it unnecessary.
> - **Call 10 — add one honesty line to the Share modal:** "Everyone with the link sees **every column**." Hide is a viewer preference, not access control, and a non-programmer will assume hidden = private. One sentence in the modal prevents the only real surprise on the share surface.
> - **Paste into formula columns is unspecified.** Lock it: paste **skips** read-only formula cells (keeps their computed values), shows one toast ("3 cells skipped — formula column"), never 422s a paste. Proposals targeting formula cells still get 422 at the API — that part's right.
> - **Missing feature: in-session cell undo.** No spreadsheet on earth ships without ⌘Z for cell edits, and the candidates never mention it. History/Restore is too heavy for "oops, wrong cell." Lock a minimal client-side undo stack for cell edits within the current edit session (revisions handle everything across sessions). This is the one genuine gap I'd call blocking for P0-3.
> - **Paste should cut a revision when it's large:** a block paste that would modify more than ~20 existing cells behaves like a risky operation and cuts a revision first, same as import. Cheap guard, prevents "paste wiped half my table, no revision" surprises.
>
> **Call 7 (proposal volume) — accept the recommended option**, with one number changed: default `max_proposals_per_hour` of 60 is high for a flood-prone surface; I'd ship the default at **20/hour per agent** and let admins raise it. The v2 "import proposal" (one card, one Accept, N-line diff) is the right eventual shape for bulk row-adds — noted, not built.
>
> **Call 11 — accept, and skip even the single "Decimals" option.** Plain numbers with stored precision and ISO dates. Per-column display formats are the first step down the formatting road (then currency, then colors, then the ribbon), and the fx bar already shows full values. Zero format options is the KISS line and it's defensible.
>
> **Call 12 — accept** (UI sans in three skins, Plex Mono for brutalist). Ledger's serif in dense cells would be genuinely hard to read; the concern is correct, not aesthetic squeamishness.
>
> **Call 13 — accept with numbers:** 1,000 rows per paste, 10,000 rows per CSV import (with the pre-import revision, larger files are a v2 problem), 200 rows per windowed fetch.
>
> **Failure-risk check:**
>
> - **Phone:** passes. The record card as the single mobile edit surface is the right call — editing 160px cells on a phone was never going to work, and the card already exists for desktop. `Table ▾` in the header, no fx bar, 44px rows, 4-target bottom bar: all consistent with Docs' tested mobile grammar.
> - **Non-programmer:** passes, with the formula hint added above. The footer aggregates are the quiet hero of this design — the most common spreadsheet job (sum/count the visible rows) requires zero syntax. The type-change dry-run line and revision-first undo protect the dangerous moments.
> - **Sibling suite:** passes. Same nav shape, same drawer cap, same share-page skeleton, same 409 banner grammar, same skin tokens 1:1. The one deliberate divergence — always-editable grid vs Docs' read-first — is correctly justified (a spreadsheet with an Edit button fails the "ready to type" test) and correctly bounded (lease silent, never blocks, one muted line). Document the divergence in VISUAL-SPEC as a named exception so future suites don't "fix" it.
>
> **One thing Opus should double-check when locking:** the row-naming rule for cell diffs ("rows named by their first-column value") needs one clause — *named as of that revision*, so a diff that itself changed the first column still reads sensibly.
>
> That's the full pass. With the formula comparison operators, the undo stack, and the paste rules added, I'd lock this set.
>
> ---
>
> Handing that to Opus as-is should produce a clean VISUAL-SPEC.

---

## 2. Lock applied (input for `VISUAL-SPEC.md`)

The `A`-numbers below index Athena's calls. `VISUAL-SPEC.md` §0.1 restates the lock with its own `L`-numbers.

### 2.1 Athena's changes and additions

| # | Call | Athena | **Locked** | Spec |
|---|---|---|---|---|
| A1 | Fork #4 / §4.1 formula model | Lock C (hybrid) and the six constraints; A1 inside formulas is "incoherent with a personal-view product" | **As Athena.** Column formulas with id-keyed `[Column]` references, plus a filter-aware footer aggregate. No A1 inside formulas; A1 is navigation only. | §6, L1 |
| A2 | Comparison operators | `= ≠ < > ≤ ≥` plus `AND`, `OR`; comparisons against literals and between columns, for more than strings | **As Athena.** All six comparisons for numbers, dates, text and booleans, against literals and between columns. `AND` / `OR` are functions. | §6.2–6.3, L2 |
| A3 | `COUNT`, `CONCAT` / `&` | "Yes, add both. Nothing beyond that." | **As Athena.** The function list is exactly `SUM MIN MAX AVERAGE COUNT ROUND IF AND OR CONCAT`, plus the `&` operator. | §6.2, L2 |
| A4 | Formula hint | One line inside the add-column popover: the three allowed patterns with examples | **As Athena.** `Math · Join · Check`, one line, no other tutorial. | §5.7, L3 |
| A5 | Call 3: snapshot size | Whole-workbook under ~4 MB; per-table beyond, at the same boundaries; restore whole-workbook only | **As Athena**, with ~4 MB pinned to **4 MiB** (4,194,304 bytes, the same unit as the shipped 8 MiB cap). Per-table snapshots live inside `snapshot_json`. Restore is whole-workbook only. | §8.2, L8 |
| A6 | Call 10: share honesty line | "Everyone with the link sees **every column**." | **As Athena**, verbatim, in the Share modal (plus "Hiding a column only hides it for you."). | §13.1, L11 |
| A7 | Paste into formula columns | Skip read-only formula cells, keep computed values, one toast "3 cells skipped — formula column", never a 422 on paste; proposals targeting formula cells still get 422 | **As Athena.** The same skip applies to cut and clear. | §5.5, §6.4, §9.3, L7 |
| A8 | In-session cell undo | A minimal client-side stack for cell edits in the current session; "blocking for P0-3" | **As Athena.** `⌘/Ctrl+Z` / `⌘/Ctrl+Shift+Z`, one stack per table, depth 100, in memory only. Each undo is a version-checked save that never overwrites another user. There are visible `↶ ↷` buttons, because every shortcut must decorate a control. | §5.6, L6 |
| A9 | Large paste cuts a revision | A paste modifying more than ~20 existing cells cuts a revision first | **As Athena**, pinned at **more than 20** cells in existing rows whose value changes. The same guard applies to cut and clear. | §5.5, §8.1, L7 |
| A10 | Call 7: proposal volume | Accept the recommendation (no bulk accept; rely on the rate limit), default **20/hour per agent**, admin-raisable; v2 import proposal noted, not built | **As Athena.** | §9.4, §11, L10 |
| A11 | Call 11: number display | Accept, and **skip even the single Decimals option** | **As Athena.** No display-format options at all; ISO dates. | §5.16, L12 |
| A12 | Call 12: grid font | UI sans in three skins, Plex Mono for brutalist | **As Athena.** Ledger loads IBM Plex Sans for the grid; Crimson Pro never appears in cells. | §16.3, L13 |
| A13 | Call 13: limits | 1,000 rows per paste, 10,000 rows per CSV import, 200 rows per windowed fetch | **As Athena.** An over-cap import is refused whole. | §5.5, §5.15, §7.1, L14 |
| A14 | Diff row naming | Rows named by first-column value **as of that revision** | **As Athena.** Named from the selected (older) revision; added rows from the newer side; `(blank)` when empty. | §8.3, L9 |
| A15 | Always-editable grid | Document the divergence from Docs as a **named exception** so later suites don't "fix" it | **As Athena.** | §0.3, §5.13, L5 |

### 2.2 Accepted as-is (candidate pick locked)

| # | Candidate item | Athena | **Locked** | Spec |
|---|---|---|---|---|
| A16 | Fork #1 nav budget | Accepted | `Sheets · Proposals (n) · Agents · ⚙ Settings` + `Search ⌘K` button | §2.4, L17 |
| A17 | Fork #2 two screens | Accepted | Home workbook table → workbook page with tabs | §4, §5, L18 |
| A18 | Fork #3 geometry | Accepted (phone check: record card as the single mobile edit surface, `Table ▾`, no `fx`, 44px rows, 4-target bar) | As candidates | §3, §3.2 |
| A19 | Fork #6 tabs | Accepted | Bottom tabs ≥ 768px, `Table ▾` below | §5.11 |
| A20 | Fork #7 add column | Accepted (+ A4 hint) | One popover; type-change dry-run line; revision first | §5.7–5.8 |
| A21 | Fork #8 personal views | Accepted; **lock verbatim** the `≠ filter` stay-visible tag ("rows must never jump while typing") | As candidates, verbatim no-jump rule | §5.9, L19 |
| A22 | Fork #9 record card | Accepted | `Row` tab; mobile editor; Edit & Accept surface | §5.12, L21 |
| A23 | Fork #12 import | Accepted; **lock verbatim** the single date-ambiguity question and the CSV-injection guard | As candidates (+ A13 caps) | §7, L22 |
| A24 | Fork #13 share page | Accepted (+ A6 line) | Neutral table page, 1,000-row cap, `--share-chip-*` | §13, L11 |
| A25 | Fork #15 search | Accepted; **lock verbatim** that an FTS5 row result clears a personal filter, with an Undo toast | As candidates | §15, L23 |
| A26 | Fork #16 skins | Accepted; **lock verbatim** option chips reusing Calendar's six verified slots | `--sheet-*` 1:1 from `--doc-*`; `--sheet-opt-*` = `--cal-ev-*` | §16, L24 |
| A27 | Fork #17 always-editable | Accepted (+ A15 named exception) | Silent lease, never blocks, one muted line | §0.3, §5.13 |
| A28 | Drawer | **Lock verbatim:** exactly 3 tabs, with `Row` inheriting Docs' Comments slot | `Row · History · {SHEETS_COMPANION_NAME}` | §10, L15 |
| A29 | Call 1 companion label | Accepted (no persona; nothing hard-coded) | `SHEETS_COMPANION_NAME`, `SHEETS_COMPANION_ENABLED` | §14, L16 |
| A30 | Call 2 footer storage | Accepted (shared, per column, `options_json`) | As candidates; encoding follow-up §4 B3 | §6.7, L4 |
| A31 | Call 4 row numbers | Accepted (display position) | As candidates | §5.3 |
| A32 | Call 5 column letters | Accepted (muted letter shown) | As candidates | §5.3 |
| A33 | Call 6 sort depth | Accepted (one key) | As candidates | §5.9 |
| A34 | Call 8 `base_version` | Accepted (row version; new-row staleness = column deleted or retyped) | As candidates | §9.3 |
| A35 | Call 9 policy labels | Accepted | `Read-only · Propose · Full control`, sentences rewritten for tables | §11, L25 |
| A36 | Call 14 import replace | Accepted (left out) | No "Replace this table" | §7.1, L26 |
| A37 | Call 15 row order | Accepted (append; no drag-reorder) | As candidates | §5.9, L26 |
| A38 | Call 16 comments | Accepted (none in v1) | No comments anywhere | §10, L15 |

### 2.3 Forks Athena did not name (Otto rule 3: candidate pick + her related additions)

| # | Fork | **Locked** | Her additions applied | Spec |
|---|---|---|---|---|
| O1 | #4 formula model | Covered by A1 (rule 2) | A2, A3, A4 | §6 |
| O2 | #5 grid chrome | **C:** one toolbar line, frozen header, header menu, `+` column, no ribbon/menus | Undo/redo buttons on the toolbar (A8); paste rules (A7, A9); range selection, copy, cut and clear defined so that undo and paste have a well-defined target | §5.2–5.5 |
| O3 | #10 history | **B:** workbook snapshots in the drawer's `History` tab, cell diff, `⤢ Full diff`, row 409 banner | Snapshot split (A5); row names as of that revision (A14); large-paste revision (A9) | §8, §5.14 |
| O4 | #11 proposal inbox | **C:** global page + per-workbook banner, stale guard, no bulk, no grid markers | 20/hour default (A10); formula-cell proposals 422 (A7) | §9 |
| O5 | #14 companion bubble | **C:** hidden by overlay and on grid pages; companion is the drawer's third tab on the workbook page | None needed | §14, §2.2 |

---

## 3. Otto locks outside Athena's critique

### 3.1 Companion default stays `Companion`

Athena did not rename the companion (call 1 accepted as recommended: no persona, nothing hard-coded). The shipped P1-1 config defines `SHEETS_COMPANION_NAME` with default **`Companion`** and `SHEETS_COMPANION_ENABLED` with default **false** (`public/includes/config.php`). The lock keeps both, so the spec and the code agree. The visible label is `Ask Companion`. If Mark later names a companion, it is a one-line default change in `config.php` (plus its config test). No markup or CSS changes, because none may contain the name. **No persona is invented here.**

This is the only Otto lock outside Athena's critique, and it does not contradict her.

### 3.2 Locks needed to make Athena's additions coherent

These items are consequences of her calls, not overrides. Each is listed in `VISUAL-SPEC.md` §0.2.

- **Range selection, copy, cut and clear** (§5.5). Undo and paste need a defined selection. The formula-skip and > 20-cell rules apply to cut and clear exactly as to paste.
- **`↶ ↷` toolbar buttons** (§5.2). These follow the sibling rule that every shortcut decorates a visible control.
- **`Full control` confirm text** (§11). Docs' sentence "Every change stays in History" would be false for row writes, which do not cut revisions. The lock cuts a revision before a `full_manage` agent's first direct write and says so.
- **Row/table delete warns about pending proposals** (§5.5, §5.11, §5.12), because the schema cascades them.
- **Contrast fix:** obsidian `--sheet-row-selected-bg` `#2d281f` → `#231f18` (muted text measured 4.13:1, now 4.63:1). New `--sheet-grid-line` values ≥ 3:1. See `VISUAL-SPEC.md` §16.5.

---

## 4. Shipped-backend conflicts (recorded; no schema edits in P0-3)

The product lock follows Athena. Where shipped code differs, a later backend slice must catch up. No schema column was invented.

| # | Shipped | Locked | Owner |
|---|---|---|---|
| B1 | P1-3 snapshots are whole-workbook with an **8 MiB** cap (`SHEETS_SNAPSHOT_MAX_BYTES`, `413 revision.snapshot_too_large`). | Whole-workbook **< 4 MiB**; per-table beyond (inside `snapshot_json`, new `format` string); restore whole-workbook only; a table alone over the cap blocks risky operations with an honest message. | Revisions follow-up slice |
| B2 | `agent_policies.max_proposals_per_hour DEFAULT 60` (schema). | Default **20** per agent (Athena call 7). | Migration or explicit write on policy creation; the Agents UI writes 20 meanwhile |
| B3 | `sheet_columns.options_json` is a list of `{label, slot}` (`single_select`) or `[]`. | The footer aggregate is stored per column in `options_json`. | P2-2/P3 defines a backward-compatible shape and migrates |
| B4 | `sheet_columns.formula` is opaque; allowed on `single_select`; cell writes to formula columns not blocked. | Validated on save; never Select; id-keyed refs; read-only cells; 422 for direct writes and proposals. | P2-2 (formula engine) |
| B5 | Revisions are cut after structural writes, on snapshot and on restore; never for row writes. | Also before risky operations (when row writes exist since the latest revision), at session end, on accepts, and before a `full_manage` agent's first write. | Revisions follow-up slice |

Facts the UI surfaces, with no conflict: `proposals.row_id` / `table_id` cascade on delete (B6); `col_type` is `single_select` and checkboxes store `'1'`/`'0'`/`''` (B7); `list-rows` already defaults to 200 (B8); the lease never gates writes and the client never forces it (B9); `create-workbook` starts empty, so the admin `+ New workbook` adds the default `Table 1` / `Name` / one row in the same transaction (B10).
