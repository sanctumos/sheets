<?php
// Sanctum Sheets - server helpers for the always-editable workbook grid (VISUAL-SPEC §5, P5-2).
//
// - sheetsGridWindow: a windowed, personally filtered/sorted page of rows (list-rows semantics) plus the read-time
//   formula error message of every formula cell that stored '' because it failed (§5.4, §6.4: errors are never
//   stored, so the admin UI asks the evaluator). Cells are never silently blank.
// - sheetsBatchWriteRows: paste / cut / clear / multi-cell undo as ONE request (§5.5 "Atomicity"). Every row is still
//   version-checked; stale rows are reported, never written. A paste/cut/clear that changes > 20 cells of existing
//   rows cuts a "Before …" revision first (L7, B5). Formula cells are never accepted (the client skips them).
// - sheetsDeleteRows: whole-row delete; n > 1 cuts a revision first (§5.5) and is all-or-nothing on versions.
// - sheetsDuplicateWorkbook: `⋯ → Duplicate workbook` ("{title} (copy)", all tables and values, formulas re-keyed).
// - sheetsGridView: the personal view (sort, f, hide) from the URL; never persisted (§5.9).

require_once __DIR__ . '/workbooks.php';
require_once __DIR__ . '/query.php';
require_once __DIR__ . '/formula.php';

const SHEETS_PASTE_MAX_ROWS = 1000;
const SHEETS_LARGE_CHANGE_CELLS = 20;
const SHEETS_PASTE_LIMIT_MESSAGE = 'Paste up to 1,000 rows at a time — use Import CSV for more.';
const SHEETS_BATCH_OPERATIONS = ['edit', 'paste', 'cut', 'clear', 'undo', 'redo'];

/**
 * Read-time formula error messages for rows (§6.5 per-cell errors).
 *
 * @param list<array<string,mixed>> $columns the table's columns
 * @param list<array<string,mixed>> $rows shaped rows (cells column_id => value)
 * @return array<int,array<int,string>> row_id => (column_id => message); rows without errors are omitted
 */
function sheetsGridFormulaErrors(array $columns, array $rows): array
{
    $plans = sheetsFormulaPlans($columns);
    $byId = array_column($columns, null, 'id');
    $out = [];
    foreach ($columns as $c) {
        // A stored formula that no longer parses (e.g. a reference to a deleted column) still never shows blank.
        if ($c['formula'] !== null && !isset($plans[$c['id']])) {
            foreach ($rows as $r) {
                $out[$r['id']][$c['id']] = sheetsGridDeletedRefMessage($c['formula'], $byId);
            }
        }
    }
    if ($plans === []) {
        return $out;
    }
    foreach ($rows as $r) {
        foreach (sheetsFormulaEvaluateRow($plans, $byId, $r['cells']) as $colId => $res) {
            if ($res['error'] !== null) {
                $out[$r['id']][$colId] = $res['error'];
            }
        }
    }
    return $out;
}

/** "[Amount] was deleted" for an unparseable stored formula, else a generic message. */
function sheetsGridDeletedRefMessage(string $formula, array $byId): string
{
    if (preg_match_all('/\[#(\d+)\]/', $formula, $m) > 0) {
        foreach ($m[1] as $id) {
            if (!isset($byId[(int)$id])) {
                return 'A referenced column was deleted';
            }
        }
    }
    return "This formula can't be read — edit it";
}

/**
 * One window of a table for the grid: list-rows semantics (limit 1..1000, default 200; sort; f) or explicit row ids,
 * plus formula errors. Personal view params are never persisted.
 *
 * @param array{limit?:mixed,offset?:mixed,sort?:mixed,f?:mixed,row_ids?:list<int>} $params
 * @return array{rows:list<array>, errors:array<int,array<int,string>>, total:int, matched:int, offset:int, limit:int}
 */
function sheetsGridWindow(int $tableId, array $params = [], ?PDO $db = null): array
{
    $db = $db ?? sheetsGetDb();
    $columns = sheetsListColumns($tableId, $db);
    if (isset($params['row_ids'])) {
        $ids = array_values(array_unique(array_filter(array_map('intval', (array)$params['row_ids']), static fn(int $i): bool => $i > 0)));
        $ids = array_slice($ids, 0, SHEETS_QUERY_MAX_LIMIT);
        $rows = [];
        foreach ($ids as $id) {
            $row = sheetsGetRow($id, $db);
            if ($row !== null && $row['table_id'] === $tableId) {
                $rows[] = $row;
            }
        }
        $total = (int)$db->query('SELECT COUNT(*) FROM sheet_rows WHERE table_id = ' . $tableId)->fetchColumn();
        return ['rows' => $rows, 'errors' => sheetsGridFormulaErrors($columns, $rows), 'total' => $total, 'matched' => $total, 'offset' => 0, 'limit' => count($ids)];
    }
    $q = sheetsQueryRows($tableId, $params, $db);
    return [
        'rows' => $q['rows'], 'errors' => sheetsGridFormulaErrors($columns, $q['rows']),
        'total' => $q['total'], 'matched' => $q['matched'], 'offset' => $q['offset'], 'limit' => $q['limit'],
    ];
}

/**
 * 0-based position of a row in the current personal view (sort + f), or null when the filter hides it (§15: a search
 * hit the filter hides clears the filter first). 404 row.not_found when the row is not in this table.
 */
function sheetsGridLocateRow(int $tableId, int $rowId, array $params = [], ?PDO $db = null): ?int
{
    $db = $db ?? sheetsGetDb();
    $row = sheetsGetRow($rowId, $db);
    if ($row === null || $row['table_id'] !== $tableId) {
        throw new SheetsNotFoundException('Row not found.', 'row.not_found');
    }
    $columns = sheetsListColumns($tableId, $db);
    $q = sheetsQuerySql($tableId, sheetsParseFilters($params['f'] ?? null, $columns), sheetsParseSort($params['sort'] ?? null, $columns), $db);
    $stmt = $db->prepare("SELECT r.id {$q['from']} ORDER BY {$q['order']}");
    $stmt->execute($q['bind']);
    $pos = array_search($rowId, array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)), true);
    return $pos === false ? null : $pos;
}

/** Non-empty cells of one column (the Delete column confirm: "{n} values will be removed", §5.8). */
function sheetsColumnValueCount(int $columnId, PDO $db): int
{
    $col = sheetsRequireColumn($columnId, $db);
    $stmt = $db->prepare($col['col_type'] === 'checkbox'
        ? "SELECT COUNT(*) FROM sheet_cells WHERE column_id = :c AND value_text = '1'"
        : "SELECT COUNT(*) FROM sheet_cells WHERE column_id = :c AND trim(value_text) != ''");
    $stmt->execute([':c' => $columnId]);
    return (int)$stmt->fetchColumn();
}

/**
 * The personal view from the query string (§5.9): sort=[-]slug, repeated f=slug:op[:value], hide=slug,slug. Invalid
 * parts are dropped (and reported) rather than failing the page; the first column can never be hidden.
 *
 * @return array{sort:?string, f:list<string>, hide:list<string>, dropped:list<string>}
 */
function sheetsGridView(array $columns, string $queryString): array
{
    $dropped = [];
    $sort = sheetsQueryStringList($queryString, 'sort')[0] ?? null;
    if ($sort !== null && $sort !== '') {
        try {
            sheetsParseSort($sort, $columns);
        } catch (SheetsValidationException) {
            $dropped[] = 'sort';
            $sort = null;
        }
    } else {
        $sort = null;
    }
    $filters = [];
    $seen = [];
    foreach (sheetsQueryStringList($queryString, 'f') as $f) {
        try {
            $parsed = sheetsParseFilters([$f], $columns)[0];
        } catch (SheetsValidationException) {
            $dropped[] = 'f';
            continue;
        }
        if (!isset($seen[$parsed['column']['slug']])) {
            $seen[$parsed['column']['slug']] = true;
            $filters[] = $f;
        }
    }
    $slugs = array_column($columns, 'slug');
    $hide = [];
    foreach (sheetsQueryStringList($queryString, 'hide') as $h) {
        foreach (explode(',', $h) as $slug) {
            $slug = strtolower(trim($slug));
            if ($slug === '' || in_array($slug, $hide, true)) {
                continue;
            }
            if (!in_array($slug, $slugs, true) || $slug === ($slugs[0] ?? null)) {
                $dropped[] = 'hide';
                continue;
            }
            $hide[] = $slug;
        }
    }
    return ['sort' => $sort, 'f' => $filters, 'hide' => $hide, 'dropped' => array_values(array_unique($dropped))];
}

/** Pending proposals per row (B6: deleting a row discards them). @return array<int,int> */
function sheetsPendingProposalsForRows(array $rowIds, PDO $db): array
{
    $rowIds = array_values(array_filter(array_map('intval', $rowIds), static fn(int $i): bool => $i > 0));
    if ($rowIds === []) {
        return [];
    }
    $stmt = $db->query("SELECT row_id, COUNT(*) AS n FROM proposals WHERE status = 'pending' AND row_id IN (" . implode(',', $rowIds) . ') GROUP BY row_id');
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[(int)$r['row_id']] = (int)$r['n'];
    }
    return $out;
}

/** Pending proposals on one live workbook (the §5.1 banner). */
function sheetsPendingProposalsForWorkbook(int $workbookId, PDO $db): int
{
    $stmt = $db->prepare("SELECT COUNT(*) FROM proposals WHERE status = 'pending' AND workbook_id = :w");
    $stmt->execute([':w' => $workbookId]);
    return (int)$stmt->fetchColumn();
}

/** Pending proposals on one table (the Delete table confirm, B6). */
function sheetsPendingProposalsForTable(int $tableId, PDO $db): int
{
    $stmt = $db->prepare("SELECT COUNT(*) FROM proposals WHERE status = 'pending' AND table_id = :t");
    $stmt->execute([':t' => $tableId]);
    return (int)$stmt->fetchColumn();
}

// ---------------------------------------------------------------- batch writes (paste / cut / clear / undo)

/** "paste into Deals" / "clearing cells in Deals" (§5.5 change summaries, prefixed "Before "). */
function sheetsBatchOperationLabel(string $operation, string $tableName): string
{
    return $operation === 'paste' ? "paste into $tableName" : "clearing cells in $tableName";
}

/**
 * Apply a paste / cut / clear / multi-cell undo in ONE transaction (§5.5, §5.6).
 *
 * Input: operation (edit|paste|cut|clear|undo|redo), updates [{row_id, expected_version, cells{column_id|slug: value}}],
 * creates [{cells{…}}] (new rows appended in order; paste only). At most 1,000 rows in total (400 paste.too_many_rows
 * with the §5.5 sentence). Every value is type-checked first and a formula column is a 422 formula.read_only, so a
 * bad batch writes nothing. Rows whose version is stale are NOT written and come back in `conflicts` with the live
 * row. A paste / cut / clear changing more than 20 cells of existing rows cuts "Before paste into {table}" /
 * "Before clearing cells in {table}" first (when row writes exist since the latest revision). Undo / redo never cut.
 * Rows whose values would not change are left alone (no version bump).
 *
 * @return array{rows:list<array>, created:list<array>, conflicts:list<array>, errors:array, changed_cells:int,
 *               revision_before:?array, workbook:array}
 */
function sheetsBatchWriteRows(int $tableId, array $in, int $userId, ?PDO $db = null): array
{
    $db = $db ?? sheetsGetDb();
    $table = sheetsRequireTable($tableId, $db);
    $op = is_string($in['operation'] ?? null) && $in['operation'] !== '' ? $in['operation'] : 'edit';
    if (!in_array($op, SHEETS_BATCH_OPERATIONS, true)) {
        throw new SheetsValidationException('operation must be one of: ' . implode(', ', SHEETS_BATCH_OPERATIONS) . '.', 'validation.invalid_operation');
    }
    $updates = $in['updates'] ?? [];
    $creates = $in['creates'] ?? [];
    if (!is_array($updates) || !array_is_list($updates) || !is_array($creates) || !array_is_list($creates)) {
        throw new SheetsValidationException('updates and creates must be lists.', 'validation.invalid_batch');
    }
    if ($updates === [] && $creates === []) {
        throw new SheetsValidationException('Nothing to write (updates, creates).', 'validation.no_changes');
    }
    if (count($updates) + count($creates) > SHEETS_PASTE_MAX_ROWS) {
        throw new SheetsValidationException(SHEETS_PASTE_LIMIT_MESSAGE, 'paste.too_many_rows', ['max_rows' => SHEETS_PASTE_MAX_ROWS]);
    }
    if ($creates !== [] && $op !== 'paste') {
        throw new SheetsValidationException('Only a paste can append rows.', 'validation.invalid_batch');
    }
    // Validate everything before writing anything.
    $plan = [];
    $seen = [];
    foreach ($updates as $u) {
        $rowId = is_array($u) ? (int)($u['row_id'] ?? 0) : 0;
        if ($rowId < 1 || isset($seen[$rowId])) {
            throw new SheetsValidationException('Each update needs a distinct row_id.', 'validation.invalid_batch');
        }
        $seen[$rowId] = true;
        $plan[] = ['row_id' => $rowId, 'expected' => sheetsExpectedVersion($u), 'patch' => sheetsResolveCellPatch($tableId, $u['cells'] ?? null, $db)];
    }
    $createPatches = array_map(static fn(mixed $c): array => sheetsResolveCellPatch($tableId, is_array($c) ? ($c['cells'] ?? []) : null, $db), $creates);

    return sheetsTransaction($db, function () use ($db, $table, $op, $plan, $createPatches, $userId): array {
        sheetsTouchWorkbook($table['workbook_id'], $userId, $db);
        $current = sheetsLoadRowCells(array_column($plan, 'row_id'), $db);
        $versions = [];
        if ($plan !== []) {
            $stmt = $db->query('SELECT id, version, table_id FROM sheet_rows WHERE id IN (' . implode(',', array_column($plan, 'row_id')) . ')');
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if ((int)$r['table_id'] === $table['id']) {
                    $versions[(int)$r['id']] = (int)$r['version'];
                }
            }
        }
        $conflicts = [];
        $writes = [];
        $changed = 0;
        foreach ($plan as $p) {
            if (!isset($versions[$p['row_id']])) {
                throw new SheetsNotFoundException('Row not found.', 'row.not_found');
            }
            if ($versions[$p['row_id']] !== $p['expected']) {
                $conflicts[] = ['row_id' => $p['row_id'], 'expected_version' => $p['expected'], 'row' => sheetsRequireRow($p['row_id'], $db)];
                continue;
            }
            $diff = array_filter($p['patch'], static fn(string $v, int $colId): bool => ($current[$p['row_id']][$colId] ?? '') !== $v, ARRAY_FILTER_USE_BOTH);
            if ($diff !== []) {
                $writes[$p['row_id']] = $diff;
                $changed += count($diff);
            }
        }
        $before = null;
        if (in_array($op, ['paste', 'cut', 'clear'], true) && $changed > SHEETS_LARGE_CHANGE_CELLS) {
            $before = sheetsCutBeforeRisky($table['workbook_id'], sheetsBatchOperationLabel($op, $table['name']), $userId, $db);
        }
        $bump = $db->prepare('UPDATE sheet_rows SET version = version + 1, updated_at = :n WHERE id = :id');
        $touched = [];
        foreach ($writes as $rowId => $patch) {
            $bump->execute([':n' => sheetsUtcNow(), ':id' => $rowId]);
            sheetsWriteCells($rowId, $patch, $db);
            $touched[] = $rowId;
        }
        $created = [];
        $now = sheetsUtcNow();
        $insRow = $db->prepare(
            'INSERT INTO sheet_rows (table_id, sort_order, version, created_at, updated_at)
             VALUES (:t, (SELECT COALESCE(MAX(sort_order), 0) + 1 FROM sheet_rows WHERE table_id = :t), 1, :n, :n)'
        );
        $fill = $db->prepare("INSERT INTO sheet_cells (row_id, column_id, value_text, created_at, updated_at) SELECT :r, id, '', :n, :n FROM sheet_columns WHERE table_id = :t");
        foreach ($createPatches as $patch) {
            $insRow->execute([':t' => $table['id'], ':n' => $now]);
            $rowId = (int)$db->lastInsertId();
            $fill->execute([':r' => $rowId, ':n' => $now, ':t' => $table['id']]);
            sheetsWriteCells($rowId, $patch, $db);
            $created[] = $rowId;
        }
        $all = array_merge($touched, $created);
        if ($all !== []) {
            sheetsFormulaRecompute($table['id'], $all, $db);
            foreach ($all as $rowId) {
                sheetsFtsSyncRow($rowId, $db);
            }
        }
        $rows = array_map(static fn(int $id): array => sheetsRequireRow($id, $db), $touched);
        $new = array_map(static fn(int $id): array => sheetsRequireRow($id, $db), $created);
        return [
            'rows' => $rows,
            'created' => $new,
            'conflicts' => $conflicts,
            'errors' => sheetsGridFormulaErrors(sheetsListColumns($table['id'], $db), array_merge($rows, $new)),
            'changed_cells' => $changed,
            'revision_before' => $before,
            'workbook' => sheetsRequireWorkbook($table['workbook_id'], false, $db),
        ];
    });
}

/**
 * Delete whole rows of one table (§5.5 whole-row selection). Input rows [{row_id, expected_version}]. Every version
 * must match or nothing is deleted (409 row.version_conflict listing the stale rows). More than one row cuts
 * "Before deleting {n} rows from {table}" first. dry_run=true only counts (and the pending proposals the delete
 * would discard, B6) for the confirm sentence.
 *
 * @return array{deleted:int, pending_proposals:int, rows:list<array>, revision_before:?array, workbook:array, dry_run:bool}
 */
function sheetsDeleteRows(int $tableId, array $in, int $userId, ?PDO $db = null): array
{
    $db = $db ?? sheetsGetDb();
    $table = sheetsRequireTable($tableId, $db);
    $list = $in['rows'] ?? null;
    if (!is_array($list) || $list === [] || !array_is_list($list) || count($list) > SHEETS_PASTE_MAX_ROWS) {
        throw new SheetsValidationException('rows must be a list of 1 to 1,000 {row_id, expected_version}.', 'validation.invalid_rows');
    }
    $want = [];
    foreach ($list as $r) {
        $id = is_array($r) ? (int)($r['row_id'] ?? 0) : 0;
        if ($id < 1) {
            throw new SheetsValidationException('Each row needs a row_id.', 'validation.invalid_rows');
        }
        $want[$id] = sheetsExpectedVersion($r);
    }
    $dry = sheetsInputBool($in['dry_run'] ?? false);
    return sheetsTransaction($db, function () use ($db, $table, $want, $dry, $userId): array {
        if (!$dry) {
            sheetsTouchWorkbook($table['workbook_id'], $userId, $db);
        }
        $rows = [];
        $stale = [];
        foreach ($want as $id => $expected) {
            $row = sheetsGetRow($id, $db);
            if ($row === null || $row['table_id'] !== $table['id']) {
                throw new SheetsNotFoundException('Row not found.', 'row.not_found');
            }
            if (!$dry && $row['version'] !== $expected) {
                $stale[] = $row;
            }
            $rows[] = $row;
        }
        $pending = array_sum(sheetsPendingProposalsForRows(array_keys($want), $db));
        if ($dry) {
            return ['deleted' => 0, 'pending_proposals' => $pending, 'rows' => $rows, 'revision_before' => null,
                'workbook' => sheetsRequireWorkbook($table['workbook_id'], true, $db), 'dry_run' => true];
        }
        if ($stale !== []) {
            throw new SheetsConflictException(
                count($stale) . ' row(s) changed since you selected them; nothing was deleted.',
                'row.version_conflict', ['rows' => $stale]
            );
        }
        $n = count($rows);
        $before = $n > 1 ? sheetsCutBeforeRisky($table['workbook_id'], "deleting $n rows from {$table['name']}", $userId, $db) : null;
        foreach (array_keys($want) as $id) {
            $db->prepare('DELETE FROM sheet_cells WHERE row_id = :r')->execute([':r' => $id]);
            $db->prepare('DELETE FROM sheet_rows WHERE id = :r')->execute([':r' => $id]);
            sheetsFtsSyncRow($id, $db);
        }
        return ['deleted' => $n, 'pending_proposals' => $pending, 'rows' => $rows, 'revision_before' => $before,
            'workbook' => sheetsRequireWorkbook($table['workbook_id'], false, $db), 'dry_run' => false];
    });
}

// ---------------------------------------------------------------- duplicate workbook (§5.1 ⋯)

/**
 * `Duplicate workbook`: a new workbook "{title} (copy)" with every table, column (type, options, footer, formula) and
 * value, at version 1 with one revision. Formula references are re-keyed to the copy's column ids. Proposals, share
 * links, leases and history are not copied.
 */
function sheetsDuplicateWorkbook(int $workbookId, int $userId, ?PDO $db = null): array
{
    $db = $db ?? sheetsGetDb();
    $src = sheetsRequireWorkbook($workbookId, false, $db);
    $snap = sheetsBuildWorkbookSnapshot($workbookId, $db);
    $title = mb_substr($src['title'] . ' (copy)', 0, SHEETS_MAX_TITLE_LENGTH);
    return sheetsTransaction($db, function () use ($db, $snap, $title, $src, $userId): array {
        $slug = sheetsUniqueSlug(sheetsSlugify($title, 'workbook'), static fn(string $s): bool => sheetsWorkbookSlugTaken($s, null, $db));
        $now = sheetsUtcNow();
        $db->prepare(
            'INSERT INTO workbooks (slug, title, version, created_by_user_id, updated_by_user_id, created_at, updated_at)
             VALUES (:s, :t, 1, :u, :u, :n, :n)'
        )->execute([':s' => $slug, ':t' => $title, ':u' => $userId, ':n' => $now]);
        $wbId = (int)$db->lastInsertId();
        $insTable = $db->prepare('INSERT INTO sheet_tables (workbook_id, slug, name, sort_order, created_at, updated_at) VALUES (:w, :s, :n, :o, :t, :t)');
        $insCol = $db->prepare(
            'INSERT INTO sheet_columns (table_id, slug, name, col_type, options_json, sort_order, formula, created_at, updated_at)
             VALUES (:t, :s, :n, :ty, :op, :o, NULL, :now, :now)'
        );
        $setFormula = $db->prepare('UPDATE sheet_columns SET formula = :f WHERE id = :id');
        $insRow = $db->prepare('INSERT INTO sheet_rows (table_id, sort_order, version, created_at, updated_at) VALUES (:t, :o, 1, :n, :n)');
        $insCell = $db->prepare('INSERT INTO sheet_cells (row_id, column_id, value_text, created_at, updated_at) VALUES (:r, :c, :v, :n, :n)');
        foreach ($snap['tables'] as $t) {
            $insTable->execute([':w' => $wbId, ':s' => $t['slug'], ':n' => $t['name'], ':o' => $t['sort_order'], ':t' => $now]);
            $tableId = (int)$db->lastInsertId();
            $map = [];
            foreach ($t['columns'] as $c) {
                $insCol->execute([':t' => $tableId, ':s' => $c['slug'], ':n' => $c['name'], ':ty' => $c['col_type'],
                    ':op' => sheetsEncodeColumnOptions($c['options'], $c['footer']), ':o' => $c['sort_order'], ':now' => $now]);
                $map[(int)$c['id']] = (int)$db->lastInsertId();
            }
            foreach ($t['columns'] as $c) {
                if ($c['formula'] !== null) {
                    $setFormula->execute([':f' => sheetsRekeyFormula($c['formula'], $t['columns'], $map), ':id' => $map[(int)$c['id']]]);
                }
            }
            foreach ($t['rows'] as $r) {
                $insRow->execute([':t' => $tableId, ':o' => $r['sort_order'], ':n' => $now]);
                $rowId = (int)$db->lastInsertId();
                foreach ($map as $old => $new) {
                    $insCell->execute([':r' => $rowId, ':c' => $new, ':v' => (string)($r['cells'][$old] ?? ''), ':n' => $now]);
                }
            }
        }
        sheetsCutRevision($wbId, 'Duplicated from "' . $src['title'] . '"', $userId, $db);
        sheetsFtsSyncWorkbook($wbId, $db);
        $wb = sheetsRequireWorkbook($wbId, false, $db);
        sheetsEmitWorkbookEvent($db, 'workbook.created', $wb, $userId);
        return $wb;
    });
}

/** Stored formula with its [#old] references re-keyed to [#new] (via the parser, so text literals are untouched). */
function sheetsRekeyFormula(string $stored, array $columns, array $map): string
{
    $ast = sheetsFormulaParseStored($stored, $columns);
    if ($ast === null) {
        return $stored;
    }
    return '= ' . sheetsFormulaSerialize($ast, static fn(int $id): string => '[#' . ($map[$id] ?? $id) . ']');
}

// ---------------------------------------------------------------- server render (first window; grid.js mirrors it)

/** Header glyph per type (§5.3); a formula column shows `=` instead. */
const SHEETS_TYPE_GLYPHS = ['text' => 'Aa', 'number' => '#', 'date' => '📅', 'checkbox' => '☑', 'single_select' => '◉'];

/** Display column letter for a 0-based display index: A … Z, AA … (§5.3; display addresses only, never stored). */
function sheetsColumnLetter(int $index): string
{
    $s = '';
    for ($n = $index + 1; $n > 0; $n = intdiv($n - 1, 26)) {
        $s = chr(65 + ($n - 1) % 26) . $s;
    }
    return $s;
}

/** The header's accessible name: "{name}, {type}{, formula}" (§5.3). */
function sheetsColumnAccessibleName(array $c): string
{
    return $c['name'] . ', ' . SHEETS_COLUMN_TYPE_LABELS[$c['col_type']] . ($c['formula'] !== null ? ', formula' : '');
}

/**
 * One `th.sheet-col` (§2.5, §5.3): muted letter, type glyph (`=` for formulas), name (ellipsis) and `▾`.
 *
 * @param ?array{column:string,direction:string} $sort the active personal sort
 */
function sheetsGridHeaderCellHtml(array $c, int $displayIndex, ?array $sort): string
{
    $glyph = $c['formula'] !== null ? '=' : SHEETS_TYPE_GLYPHS[$c['col_type']];
    $ariaSort = $sort !== null && $sort['column'] === $c['slug'] ? ($sort['direction'] === 'desc' ? 'descending' : 'ascending') : 'none';
    $name = sheetsE($c['name']);
    return '<th class="sheet-col" role="columnheader" scope="col" data-column-id="' . $c['id'] . '" data-col-type="' . sheetsE($c['col_type']) . '"'
        . ' data-formula="' . ($c['formula'] !== null ? '1' : '0') . '" aria-sort="' . $ariaSort . '" aria-label="' . sheetsE(sheetsColumnAccessibleName($c)) . '" tabindex="-1">'
        . '<div class="sheet-col__inner"><span class="sheet-col__letter" aria-hidden="true">' . sheetsColumnLetter($displayIndex) . '</span>'
        . '<span class="sheet-col__glyph" aria-hidden="true">' . $glyph . '</span><span class="sheet-col__name">' . $name . '</span>'
        . '<button type="button" class="sheet-col__menu" aria-label="' . $name . ' column menu" aria-haspopup="menu" tabindex="-1">▾</button></div>'
        . '<span class="sheet-col__resize" aria-hidden="true"></span></th>';
}

/**
 * Inner HTML of one cell by type (§5.4): text single line (newlines as ↵), number raw stored value (grid.js applies
 * Intl grouping in the browser, §5.16), ISO date, a real checkbox, one option chip; a formula error shows `⚠`
 * (never blank).
 */
function sheetsGridCellInner(array $c, string $v, ?string $error, bool $readonly): string
{
    if ($error !== null) {
        return '<span class="sheet-cell__err" aria-hidden="true">⚠</span><span class="visually-hidden">Error: ' . sheetsE($error) . '</span>';
    }
    switch ($c['col_type']) {
        case 'checkbox':
            return '<input type="checkbox" class="sheet-check" tabindex="-1" aria-label="' . sheetsE($c['name']) . '"'
                . ($v === '1' ? ' checked' : '') . ($readonly ? ' disabled' : '') . '>';
        case 'single_select':
            if ($v === '') {
                return '';
            }
            $slot = 1;
            foreach ($c['options'] as $o) {
                if ($o['label'] === $v) {
                    $slot = (int)$o['slot'];
                }
            }
            return '<span class="sheet-opt" data-slot="' . $slot . '">' . sheetsE($v) . '</span>';
        case 'text':
            return sheetsE(str_replace(["\r\n", "\n", "\r"], '↵', $v));
        default:
            return sheetsE($v);
    }
}

/** One `td.sheet-cell[role=gridcell]` (§2.5). */
function sheetsGridCellHtml(array $c, string $v, ?string $error, bool $trashed, bool $active = false): string
{
    $readonly = $trashed || $c['formula'] !== null;
    return '<td class="sheet-cell" role="gridcell" data-column-id="' . $c['id'] . '" data-col-type="' . sheetsE($c['col_type']) . '"'
        . ' aria-selected="' . ($active ? 'true' : 'false') . '" aria-readonly="' . ($readonly ? 'true' : 'false') . '"'
        . ' data-error="' . ($error !== null ? '1' : '0') . '"' . ($error !== null ? ' title="' . sheetsE($error) . '"' : '')
        . ($active ? ' data-active="1"' : '') . ' tabindex="' . ($active ? '0' : '-1') . '">'
        . sheetsGridCellInner($c, $v, $error, $readonly) . '</td>';
}

/**
 * One `tr.sheet-row` (§2.5) with its gutter (display row number + the `⤢` record-card opener).
 *
 * @param list<array> $columns visible columns in display order
 * @param array<int,string> $errors column_id => message for this row
 * @param ?int $activeColumnId the active cell's column on this row
 */
function sheetsGridRowHtml(array $row, int $displayIndex, array $columns, array $errors, bool $trashed, ?int $activeColumnId = null): string
{
    $n = $displayIndex + 1;
    $out = '<tr class="sheet-row" role="row" data-row-id="' . $row['id'] . '" data-row-version="' . $row['version'] . '" aria-rowindex="' . ($n + 1) . '"'
        . ' data-filter-miss="0" data-conflict="0">'
        . '<th class="sheet-gutter" role="rowheader" scope="row"' . ($activeColumnId !== null ? ' data-active="1"' : '') . '>'
        . '<span class="sheet-gutter__n">' . $n . '</span>'
        . '<button type="button" class="sheet-gutter__card" tabindex="-1" aria-label="Open row ' . $n . '">⤢</button></th>';
    foreach ($columns as $c) {
        $out .= sheetsGridCellHtml($c, (string)($row['cells'][$c['id']] ?? ''), $errors[$c['id']] ?? null, $trashed, $activeColumnId === $c['id']);
    }
    return $out . '<td class="sheet-cell-pad" aria-hidden="true"></td></tr>';
}

/** Name of the active lease holder when it is someone else (§5.13: the lease line is shown only to other users). */
function sheetsLeaseLineName(array $wb, int $viewerId, PDO $db): ?string
{
    $holder = $wb['lease']['active'] ? $wb['lease']['locked_by'] : null;
    if ($holder === null || $holder === $viewerId) {
        return null;
    }
    return sheetsUserLabels([$holder], $db)[$holder]['name'] ?? null;
}
