# Sanctum Sheets — documentation

- **Architecture & build plan:** Tasks Doc #2074 (working copy: [`ARCHITECTURE.md`](ARCHITECTURE.md)).
- **P0-1 visionboard & teardowns:** Tasks Doc #2075 (working copy: [`VISIONBOARD.md`](VISIONBOARD.md)). It is built from competitor captures and the NewDev YouTube corpus.
- **P0-2 KISS interface candidates:** [`UX-CANDIDATES.md`](UX-CANDIDATES.md). These are historical candidates and are **superseded by `VISUAL-SPEC.md`** wherever the two differ.
- **P0-3 visual contract (LOCKED):** [`VISUAL-SPEC.md`](VISUAL-SPEC.md). It **supersedes `UX-CANDIDATES.md`**. It locks the hybrid formula model (column formulas + filter-aware footer, no A1 inside formulas), the always-editable grid as a named exception to Docs' read-first View, the four-skin `--sheet-*` tokens with WCAG contrast tables, and the replacement text for Doc #2074's formula line (§0.5). Athena's verbatim critique and the lock table are in [`ATHENA-UX-DECISIONS.md`](ATHENA-UX-DECISIONS.md).

The SQLite schema (workbooks, tables, columns, rows, cells, revisions, FTS5) is defined in `tools/migrations/001_initial.sql`. Schema documentation and the HTTP API land in later slices.

- **P2-1 query & search APIs (no UI):** `list-rows.php` takes the personal `sort=[-]slug` and repeated `f=slug:op:value` filters (wire format in `public/includes/query.php`), applied server-side over the whole table with `meta.total` / `meta.matched`; `search.php?q=` is FTS5 over live workbooks and rows (`public/includes/search.php`).
- **P2-2 formula engine & footer aggregates (no UI):** column formulas in the locked v1 language (VISUAL-SPEC §6) are parsed and validated on save, stored with id-keyed references (`= [#12] * [#13]`), evaluated server-side into the cells (errors store empty) and read-only to cell writes (`422 formula.read_only`); `validate-formula.php` is the dry run and `table-footer.php?table_id=&f=…` returns the per-column footer aggregates over the filtered rows (`public/includes/formula.php`).
