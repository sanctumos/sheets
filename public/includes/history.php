<?php
// Sanctum Sheets - revision History: the cell diff between two workbook snapshots, its summary line, the
// `table.sheet-diff` renderer, and the A/B compare used by /admin/history.php and the drawer's History tab.
// Contract: docs/VISUAL-SPEC.md §8.3 (History tab), §8.4 (history.php), §2.5 "Cell diff", L8, L9.
//
// Rules this file enforces:
// - Rows are NEVER named by row number or A1 address. A row is named by its first-column value as of the OLD side
//   (first column = lowest sort_order in that side's table); a row added since is named by its NEW-side value;
//   an empty name shows `(blank)` (L9).
// - Structural changes read in words: "+ column Weighted (formula)", "− table Notes (34 rows)", "Status: Text → Select".
// - Values are shown as stored: numbers raw, dates ISO, checkbox TRUE/FALSE, select by label. Formulas always by
//   column name (sheetsFormulaDisplay), never `[#88]`.
// - No word-level highlighting: a changed cell is one `− before` cell and one `+ after` cell.

require_once __DIR__ . '/revisions.php';
require_once __DIR__ . '/workbooks.php';
require_once __DIR__ . '/formula.php';

const SHEETS_HISTORY_DRAWER_CLAMP = 24;
const SHEETS_HISTORY_BLANK = '(blank)';
const SHEETS_HISTORY_TYPE_LABELS = [
    'text' => 'Text', 'number' => 'Number', 'date' => 'Date', 'checkbox' => 'Checkbox', 'single_select' => 'Select',
];

/** UI label for a column type (Text/Number/Date/Checkbox/Select). */
function sheetsHistoryTypeLabel(mixed $type): string
{
    return SHEETS_HISTORY_TYPE_LABELS[$type] ?? 'Text';
}

/** A stored cell value as History shows it: checkbox TRUE/FALSE, everything else exactly as stored. */
function sheetsHistoryCellText(array $column, mixed $value): string
{
    $s = is_scalar($value) ? (string)$value : '';
    if (($column['col_type'] ?? 'text') === 'checkbox') {
        return $s === '1' ? 'TRUE' : 'FALSE';
    }
    return $s;
}

/** Snapshot items (tables/columns/rows) keyed by id, in sort_order (ties by id). @return array<int,array> */
function sheetsHistoryById(mixed $items): array
{
    $list = array_values(array_filter(is_array($items) ? $items : [], static fn($i): bool => is_array($i) && isset($i['id'])));
    usort($list, static fn(array $a, array $b): int => [(int)($a['sort_order'] ?? 0), (int)$a['id']] <=> [(int)($b['sort_order'] ?? 0), (int)$b['id']]);
    $out = [];
    foreach ($list as $i) {
        $out[(int)$i['id']] = $i;
    }
    return $out;
}

/** The row's name from the table's first column (lowest sort_order), or `(blank)`. */
function sheetsHistoryRowName(array $columnsById, array $row): string
{
    $first = $columnsById === [] ? null : reset($columnsById);
    if ($first === null) {
        return SHEETS_HISTORY_BLANK;
    }
    $cells = is_array($row['cells'] ?? null) ? $row['cells'] : [];
    $raw = $cells[$first['id']] ?? $cells[(string)$first['id']] ?? '';
    $name = trim(sheetsHistoryCellText($first, $raw));
    return $name === '' ? SHEETS_HISTORY_BLANK : $name;
}

/** A row's stored value for one column id ('' when absent). */
function sheetsHistoryCell(array $row, int $columnId): mixed
{
    $cells = is_array($row['cells'] ?? null) ? $row['cells'] : [];
    return $cells[$columnId] ?? $cells[(string)$columnId] ?? '';
}

/**
 * A column's formula as display text, by name. Refs resolve against this side's columns first, then the other side's
 * (so a reference to a column deleted on one side still shows its name). Never returns `[#id]` text: an
 * unresolvable formula shows as `(formula)`.
 */
function sheetsHistoryFormulaText(?string $stored, array $columns, array $otherColumns): ?string
{
    if ($stored === null || trim($stored) === '') {
        return null;
    }
    $all = array_values($columns);
    foreach ($otherColumns as $id => $c) {
        if (!isset($columns[$id])) {
            $all[] = $c;
        }
    }
    $shown = sheetsFormulaDisplay($stored, $all);
    return $shown === null || preg_match('/\[#\d+\]/', $shown) === 1 ? '(formula)' : $shown;
}

function sheetsHistoryRowsPhrase(int $n): string
{
    return $n . ' ' . ($n === 1 ? 'row' : 'rows');
}

/**
 * The cell diff from $old to $new (both `sanctum-sheets.workbook-snapshot/1` arrays). Tables, columns and rows are
 * matched by id.
 *
 * Line order: the workbook title (group `table` = null) first, then one group per table in table order (new-side
 * sort_order; a deleted table keeps its old position). Inside a table: table add/delete/rename, then column lines
 * (add, delete, rename, type, formula) in column order, then rows in row order. An added or deleted table is one
 * line ("+ table Contacts (12 rows)") with no per-row lines. An added/deleted column is one line with no per-cell
 * lines. An added/deleted row is one `row` line followed by one `cell` line per non-empty cell (same op).
 *
 * Summary counts:
 * - cells_changed / cells_changed_by_table: changed cells in rows that exist on BOTH sides, in columns that exist on
 *   both sides (cells of added/deleted rows are counted by rows_added / rows_deleted, not here).
 * - cells_touched_by_table: cells_changed plus the non-empty cells of added and deleted rows (what a session-end
 *   "Edited {n} cells in {table}" summary usually wants). Both maps are keyed by the NEW-side table name (the old
 *   name for a deleted table), only tables with n > 0, in table order.
 *
 * @return array{summary: array<string,mixed>, lines: list<array{table:?string,table_id:?int,op:string,kind:string,
 *   change:?string,row:?string,column:?string,before:?string,after:?string,text:string}>}
 */
function sheetsDiffSnapshots(array $old, array $new): array
{
    $summary = [
        'rows_added' => 0, 'rows_deleted' => 0, 'cells_changed' => 0,
        'columns_added' => 0, 'columns_deleted' => 0, 'columns_renamed' => 0, 'columns_retyped' => 0, 'formulas_changed' => 0,
        'tables_added' => 0, 'tables_deleted' => 0, 'tables_renamed' => 0, 'title_changed' => false,
        'cells_changed_by_table' => [], 'cells_touched_by_table' => [],
    ];
    $lines = [];
    $line = static function (?string $table, ?int $tableId, string $op, string $kind, ?string $change, ?string $row, ?string $column,
        ?string $before, ?string $after, string $text) use (&$lines): void {
        $lines[] = ['table' => $table, 'table_id' => $tableId, 'op' => $op, 'kind' => $kind, 'change' => $change, 'row' => $row,
            'column' => $column, 'before' => $before, 'after' => $after, 'text' => $text];
    };

    $oldTitle = (string)($old['workbook']['title'] ?? '');
    $newTitle = (string)($new['workbook']['title'] ?? '');
    if ($oldTitle !== $newTitle) {
        $summary['title_changed'] = true;
        $line(null, null, 'chg', 'title', 'rename', null, null, $oldTitle, $newTitle, "Title: $oldTitle → $newTitle");
    }

    $oldTables = sheetsHistoryById($old['tables'] ?? []);
    $newTables = sheetsHistoryById($new['tables'] ?? []);
    // Table order: new-side sort_order; deleted tables keep their old sort_order position.
    $order = [];
    foreach ($newTables as $id => $t) {
        $order[$id] = [(int)($t['sort_order'] ?? 0), 0, $id];
    }
    foreach ($oldTables as $id => $t) {
        $order[$id] ??= [(int)($t['sort_order'] ?? 0), 1, $id];
    }
    uasort($order, static fn(array $a, array $b): int => $a <=> $b);

    foreach (array_keys($order) as $tid) {
        $ot = $oldTables[$tid] ?? null;
        $nt = $newTables[$tid] ?? null;
        if ($ot === null) {
            $name = (string)$nt['name'];
            $n = count(is_array($nt['rows'] ?? null) ? $nt['rows'] : []);
            $summary['tables_added']++;
            $line($name, $tid, 'add', 'table', null, null, null, null, "table $name (" . sheetsHistoryRowsPhrase($n) . ')',
                "+ table $name (" . sheetsHistoryRowsPhrase($n) . ')');
            continue;
        }
        if ($nt === null) {
            $name = (string)$ot['name'];
            $n = count(is_array($ot['rows'] ?? null) ? $ot['rows'] : []);
            $summary['tables_deleted']++;
            $line($name, $tid, 'del', 'table', null, null, null, "table $name (" . sheetsHistoryRowsPhrase($n) . ')', null,
                "− table $name (" . sheetsHistoryRowsPhrase($n) . ')');
            continue;
        }
        $tname = (string)$nt['name'];
        if ((string)$ot['name'] !== $tname) {
            $summary['tables_renamed']++;
            $line($tname, $tid, 'chg', 'table', 'rename', null, null, (string)$ot['name'], $tname, "table {$ot['name']} renamed to $tname");
        }

        $oldCols = sheetsHistoryById($ot['columns'] ?? []);
        $newCols = sheetsHistoryById($nt['columns'] ?? []);
        $colOrder = [];
        foreach ($newCols as $id => $c) {
            $colOrder[$id] = [(int)($c['sort_order'] ?? 0), 0, $id];
        }
        foreach ($oldCols as $id => $c) {
            $colOrder[$id] ??= [(int)($c['sort_order'] ?? 0), 1, $id];
        }
        uasort($colOrder, static fn(array $a, array $b): int => $a <=> $b);
        $shared = []; // column id => [old column, new column], in column order
        foreach (array_keys($colOrder) as $cid) {
            $oc = $oldCols[$cid] ?? null;
            $nc = $newCols[$cid] ?? null;
            if ($oc === null) {
                $cname = (string)$nc['name'];
                $what = isset($nc['formula']) && is_string($nc['formula']) && trim($nc['formula']) !== ''
                    ? 'formula' : sheetsHistoryTypeLabel($nc['col_type'] ?? 'text');
                $summary['columns_added']++;
                $line($tname, $tid, 'add', 'column', null, null, $cname, null, "column $cname ($what)", "+ column $cname ($what)");
                continue;
            }
            if ($nc === null) {
                $cname = (string)$oc['name'];
                $summary['columns_deleted']++;
                $line($tname, $tid, 'del', 'column', null, null, $cname, "column $cname", null, "− column $cname");
                continue;
            }
            $shared[$cid] = [$oc, $nc];
            $cname = (string)$nc['name'];
            if ((string)$oc['name'] !== $cname) {
                $summary['columns_renamed']++;
                $line($tname, $tid, 'chg', 'column', 'rename', null, (string)$oc['name'], (string)$oc['name'], $cname,
                    "column {$oc['name']} renamed to $cname");
            }
            $ot2 = sheetsHistoryTypeLabel($oc['col_type'] ?? 'text');
            $nt2 = sheetsHistoryTypeLabel($nc['col_type'] ?? 'text');
            if ($ot2 !== $nt2) {
                $summary['columns_retyped']++;
                $line($tname, $tid, 'chg', 'column', 'type', null, $cname, $ot2, $nt2, "$cname: $ot2 → $nt2");
            }
            $of = isset($oc['formula']) && is_string($oc['formula']) && trim($oc['formula']) !== '' ? $oc['formula'] : null;
            $nf = isset($nc['formula']) && is_string($nc['formula']) && trim($nc['formula']) !== '' ? $nc['formula'] : null;
            if ($of !== $nf) {
                $before = sheetsHistoryFormulaText($of, $oldCols, $newCols) ?? 'no formula';
                $after = sheetsHistoryFormulaText($nf, $newCols, $oldCols) ?? 'no formula';
                if ($before !== $after) {
                    $summary['formulas_changed']++;
                    $line($tname, $tid, 'chg', 'column', 'formula', null, $cname, $before, $after, "$cname formula: $before → $after");
                }
            }
        }

        // Rows: new-side order; deleted rows keep their old position.
        $oldRows = sheetsHistoryById($ot['rows'] ?? []);
        $newRows = sheetsHistoryById($nt['rows'] ?? []);
        $rowOrder = [];
        foreach ($newRows as $id => $r) {
            $rowOrder[$id] = [(int)($r['sort_order'] ?? 0), 0, $id];
        }
        foreach ($oldRows as $id => $r) {
            $rowOrder[$id] ??= [(int)($r['sort_order'] ?? 0), 1, $id];
        }
        uasort($rowOrder, static fn(array $a, array $b): int => $a <=> $b);
        $changed = 0;
        $touched = 0;
        foreach (array_keys($rowOrder) as $rid) {
            $or = $oldRows[$rid] ?? null;
            $nr = $newRows[$rid] ?? null;
            if ($or === null || $nr === null) {
                // Added rows are named on the NEW side, deleted rows on the OLD side; each non-empty cell follows.
                [$op, $row, $cols, $glyph] = $or === null ? ['add', $nr, $newCols, '+'] : ['del', $or, $oldCols, '−'];
                $rname = sheetsHistoryRowName($cols, $row);
                $summary[$or === null ? 'rows_added' : 'rows_deleted']++;
                $line($tname, $tid, $op, 'row', null, $rname, null, $op === 'del' ? 'row' : null, $op === 'add' ? 'row' : null, "$glyph row $rname");
                foreach ($cols as $cid => $c) {
                    $raw = sheetsHistoryCell($row, $cid);
                    if (!is_scalar($raw) || (string)$raw === '') {
                        continue;
                    }
                    $v = sheetsHistoryCellText($c, $raw);
                    $touched++;
                    $line($tname, $tid, $op, 'cell', null, $rname, (string)$c['name'], $op === 'del' ? $v : null, $op === 'add' ? $v : null,
                        "$rname · {$c['name']} · $glyph $v");
                }
                continue;
            }
            $rname = sheetsHistoryRowName($oldCols, $or); // L9: as of the OLD side, even when this diff changes it.
            foreach ($shared as [$oc, $nc]) {
                $before = sheetsHistoryCellText($oc, sheetsHistoryCell($or, (int)$oc['id']));
                $after = sheetsHistoryCellText($nc, sheetsHistoryCell($nr, (int)$nc['id']));
                if ($before === $after) {
                    continue;
                }
                $changed++;
                $line($tname, $tid, 'chg', 'cell', 'value', $rname, (string)$nc['name'], $before, $after,
                    "$rname · {$nc['name']} · − $before · + $after");
            }
        }
        $summary['cells_changed'] += $changed;
        if ($changed > 0) {
            $summary['cells_changed_by_table'][$tname] = ($summary['cells_changed_by_table'][$tname] ?? 0) + $changed;
        }
        if ($changed + $touched > 0) {
            $summary['cells_touched_by_table'][$tname] = ($summary['cells_touched_by_table'][$tname] ?? 0) + $changed + $touched;
        }
    }

    return ['summary' => $summary, 'lines' => $lines];
}

/** "3 rows added · 12 cells changed · 1 column renamed · 1 table deleted" (non-zero parts only), or "No changes". */
function sheetsDiffSummaryText(array $summary): string
{
    $parts = [];
    $add = static function (string $key, string $one, string $many, string $tail) use ($summary, &$parts): void {
        $n = (int)($summary[$key] ?? 0);
        if ($n > 0) {
            $parts[] = $n . ' ' . ($n === 1 ? $one : $many) . ' ' . $tail;
        }
    };
    $add('rows_added', 'row', 'rows', 'added');
    $add('rows_deleted', 'row', 'rows', 'deleted');
    $add('cells_changed', 'cell', 'cells', 'changed');
    $add('columns_added', 'column', 'columns', 'added');
    $add('columns_deleted', 'column', 'columns', 'deleted');
    $add('columns_renamed', 'column', 'columns', 'renamed');
    $add('columns_retyped', 'column type', 'column types', 'changed');
    $add('formulas_changed', 'formula', 'formulas', 'changed');
    $add('tables_added', 'table', 'tables', 'added');
    $add('tables_deleted', 'table', 'tables', 'deleted');
    $add('tables_renamed', 'table', 'tables', 'renamed');
    if (!empty($summary['title_changed'])) {
        $parts[] = 'title changed';
    }
    if ($parts === []) {
        return 'No changes';
    }
    $parts[0] = mb_strtoupper(mb_substr($parts[0], 0, 1)) . mb_substr($parts[0], 1);
    return implode(' · ', $parts);
}

/** One `− before` / `+ after` cell body: visually hidden "before:"/"after:", an aria-hidden glyph, the value. */
function sheetsHistoryDiffCellHtml(?string $value, string $side): string
{
    if ($value === null) {
        return '';
    }
    $shown = $value === '' ? '<span class="sheet-diff__empty">(empty)</span>' : sheetsHistoryE($value);
    return '<span class="visually-hidden">' . ($side === 'del' ? 'before:' : 'after:') . ' </span>'
        . '<span class="sheet-diff__glyph" aria-hidden="true">' . ($side === 'del' ? '−' : '+') . '</span> ' . $shown;
}

function sheetsHistoryE(mixed $v): string
{
    return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * `table.sheet-diff` (§2.5, §8.3, §8.4): columns `Table · Row · Column · − before · + after`, one `tbody` per table
 * with a group header row (`tr.sheet-diff__group`, sticky in the full view via CSS), each line a
 * `tr.sheet-diff__row[data-op]` with `td.sheet-diff__del` / `td.sheet-diff__add`. $clamp limits the number of lines
 * (group headers do not count); the caller adds `⤢ Full diff`. Returns '' when there are no lines. All text escaped.
 */
function sheetsRenderDiffTable(array $diff, ?int $clamp = null): string
{
    $lines = is_array($diff['lines'] ?? null) ? $diff['lines'] : [];
    if ($clamp !== null) {
        $lines = array_slice($lines, 0, max(0, $clamp));
    }
    if ($lines === []) {
        return '';
    }
    $labels = ['rename' => 'renamed', 'type' => 'type', 'formula' => 'formula'];
    $html = '<table class="table sheet-diff' . ($clamp !== null ? ' sheet-diff--clamped' : '') . '" data-lines="' . count($lines) . '">'
        . '<thead><tr><th scope="col" class="sheet-diff__table">Table</th><th scope="col" class="sheet-diff__rowname">Row</th>'
        . '<th scope="col" class="sheet-diff__col">Column</th>'
        . '<th scope="col" class="sheet-diff__del-h"><span aria-hidden="true">−</span> before</th>'
        . '<th scope="col" class="sheet-diff__add-h"><span aria-hidden="true">+</span> after</th></tr></thead>';
    $group = false;
    foreach ($lines as $l) {
        $key = $l['table_id'] ?? null;
        if ($group === false || $group !== $key) {
            $html .= ($group === false ? '' : '</tbody>') . '<tbody>'
                . '<tr class="sheet-diff__group"><th scope="colgroup" colspan="5">' . sheetsHistoryE($l['table'] ?? 'Workbook') . '</th></tr>';
            $group = $key;
        }
        $isStructure = in_array($l['kind'], ['title', 'table', 'column'], true);
        $rowCell = $isStructure
            ? ($l['op'] === 'chg' ? '<span class="sheet-diff__what">' . sheetsHistoryE($l['kind'] === 'title' ? 'title' : ($labels[$l['change']] ?? '')) . '</span>' : '')
            : sheetsHistoryE((string)$l['row']);
        $html .= '<tr class="sheet-diff__row" data-op="' . sheetsHistoryE($l['op']) . '" data-kind="' . sheetsHistoryE($l['kind']) . '">'
            . '<td class="sheet-diff__table">' . sheetsHistoryE($l['table'] ?? 'Workbook') . '</td>'
            . '<td class="sheet-diff__rowname">' . $rowCell . '</td>'
            . '<td class="sheet-diff__col">' . sheetsHistoryE((string)($l['column'] ?? '')) . '</td>'
            . '<td class="sheet-diff__del">' . sheetsHistoryDiffCellHtml($l['before'], 'del') . '</td>'
            . '<td class="sheet-diff__add">' . sheetsHistoryDiffCellHtml($l['after'], 'add') . '</td></tr>';
    }
    return $html . '</tbody></table>';
}

/**
 * The snapshot History compares for one side. A version equal to the workbook's CURRENT version uses the LIVE
 * snapshot (sheetsBuildWorkbookSnapshot), not the stored revision: row/cell edits do not cut revisions (§8.1), so
 * the stored revision for the current version can be older than what is in the tables now, and "current" in
 * History means what the grid shows. Any other version must have a stored revision (404 revision.not_found).
 */
function sheetsHistorySnapshot(int $workbookId, int $version, int $currentVersion, PDO $db): array
{
    if ($version === $currentVersion) {
        return sheetsBuildWorkbookSnapshot($workbookId, $db);
    }
    return sheetsRequireRevision($workbookId, $version, $db)['snapshot'];
}

/**
 * Compare version $a (old side: rows are named as of A) with version $b (new side). Either side may be the
 * current version, which is read LIVE (see sheetsHistorySnapshot). 404 for an unknown workbook or version.
 *
 * @return array{a:int, b:int, current:int, a_live:bool, b_live:bool, diff:array, summary_text:string}
 */
function sheetsHistoryCompare(int $wbId, int $a, int $b, PDO $db): array
{
    $current = sheetsRequireWorkbook($wbId, true, $db)['version'];
    $diff = sheetsDiffSnapshots(sheetsHistorySnapshot($wbId, $a, $current, $db), sheetsHistorySnapshot($wbId, $b, $current, $db));
    return [
        'a' => $a, 'b' => $b, 'current' => $current, 'a_live' => $a === $current, 'b_live' => $b === $current,
        'diff' => $diff, 'summary_text' => sheetsDiffSummaryText($diff['summary']),
    ];
}
