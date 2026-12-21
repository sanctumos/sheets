# Sanctum Sheets — documentation

- **Architecture & build plan:** Tasks Doc #2074 (working copy: [`ARCHITECTURE.md`](ARCHITECTURE.md)).
- **P0-1 visionboard & teardowns:** Tasks Doc #2075 (working copy: [`VISIONBOARD.md`](VISIONBOARD.md)). It is built from competitor captures and the NewDev YouTube corpus.
- **P0-2 KISS interface candidates:** [`UX-CANDIDATES.md`](UX-CANDIDATES.md). These are candidates and **not locked**. It includes the formula-model fork and proposed replacement text for Doc #2074's formula line.
- **P0-3 visual contract:** `VISUAL-SPEC.md` (not written yet). Once P0-3 locks it, it supersedes `UX-CANDIDATES.md`.

The SQLite schema (workbooks, tables, columns, rows, cells, revisions, FTS5) is defined in `tools/migrations/001_initial.sql`. Schema documentation and the HTTP API land in later slices.
