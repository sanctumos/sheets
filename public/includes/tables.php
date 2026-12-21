<?php
// Sanctum Sheets - tables, columns, rows and cells.
//
// Structural writes (tables, columns) go through sheetsStructuralWrite(): workbook expected_version, version bump,
// revision cut. Row/cell writes use the row's own version and only touch the workbook's updated_at/updated_by,
// so people editing different rows never conflict. Formula columns (formula.php) are parsed and validated on save,
// stored with id-keyed references, evaluated server-side into their cells, and read-only to cell writes (422).
//
// options_json (VISUAL-SPEC B3): a bare list of {label, slot} (single_select) or [] when the column has no footer;
// {"options": [...], "footer": "sum"} when it has one. Readers accept both. The public column payload keeps
// `options` as the bare list and exposes `footer` (sum|count|average|min|max|null) separately.

require_once __DIR__ . '/domain.php';
require_once __DIR__ . '/workbooks.php';
require_once __DIR__ . '/query.php';
require_once __DIR__ . '/formula.php';

const SHEETS_COLUMN_TYPES = ['text', 'number', 'date', 'checkbox', 'single_select'];
const SHEETS_MAX_NAME_LENGTH = 200;
const SHEETS_MAX_CELL_TEXT = 10000;
const SHEETS_MAX_FORMULA_LENGTH = 2000;
const SHEETS_MAX_SELECT_OPTIONS = 100;
const SHEETS_MAX_OPTION_LABEL = 100;
/** UI labels for col_type (VISUAL-SPEC B7: single_select is shown as Select). */
const SHEETS_COLUMN_TYPE_LABELS = ['text' => 'Text', 'number' => 'Number', 'date' => 'Date', 'checkbox' => 'Checkbox', 'single_select' => 'Select'];

// ---------------------------------------------------------------- shaping / lookup

function sheetsShapeTable(array $r): array
{
    $out = [
        'id' => (int)$r['id'],
        'workbook_id' => (int)$r['workbook_id'],
        'slug' => (string)$r['slug'],
        'name' => (string)$r['name'],
        'sort_order' => (int)$r['sort_order'],
        'created_at' => (string)$r['created_at'],
        'updated_at' => (string)$r['updated_at'],
    ];
    foreach (['column_count', 'row_count'] as $k) {
        if (isset($r[$k])) {
            $out[$k] = (int)$r[$k];
        }
    }
    return $out;
}

/**
 * Decode stored options_json in either shape: a bare list, or {"options": [...], "footer": "..."}.
 *
 * @return array{options: list<mixed>, footer: ?string}
 */
function sheetsDecodeColumnOptions(mixed $json): array
{
    $d = json_decode((string)$json, true);
    if (is_array($d) && !array_is_list($d)) {
        $footer = $d['footer'] ?? null;
        return [
            'options' => is_array($d['options'] ?? null) && array_is_list($d['options']) ? $d['options'] : [],
            'footer' => in_array($footer, SHEETS_FOOTER_AGGREGATES, true) ? $footer : null,
        ];
    }
    return ['options' => is_array($d) ? $d : [], 'footer' => null];
}

/** Stored options_json: the bare list when there is no footer (the pre-P2-2 shape), else the object form. */
function sheetsEncodeColumnOptions(array $options, ?string $footer): string
{
    return json_encode($footer === null ? array_values($options) : ['options' => array_values($options), 'footer' => $footer]);
}

function sheetsShapeColumn(array $r): array
{
    $decoded = sheetsDecodeColumnOptions($r['options_json']);
    return [
        'id' => (int)$r['id'],
        'table_id' => (int)$r['table_id'],
        'slug' => (string)$r['slug'],
        'name' => (string)$r['name'],
        'col_type' => (string)$r['col_type'],
        'options' => $decoded['options'],
        'footer' => $decoded['footer'],
        'formula' => $r['formula'] === null ? null : (string)$r['formula'],
        'sort_order' => (int)$r['sort_order'],
        'created_at' => (string)$r['created_at'],
        'updated_at' => (string)$r['updated_at'],
    ];
}

/** @param array<int,string> $cells column_id => value_text */
function sheetsShapeRow(array $r, array $cells): array
{
    return [
        'id' => (int)$r['id'],
        'table_id' => (int)$r['table_id'],
        'sort_order' => (int)$r['sort_order'],
        'version' => (int)$r['version'],
        'cells' => $cells,
        'created_at' => (string)$r['created_at'],
        'updated_at' => (string)$r['updated_at'],
    ];
}

function sheetsGetTable(int $id, ?PDO $db = null): ?array
{
    $stmt = ($db ?? sheetsGetDb())->prepare('SELECT * FROM sheet_tables WHERE id = :id');
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : sheetsShapeTable($row);
}

function sheetsRequireTable(int $id, ?PDO $db = null): array
{
    return sheetsGetTable($id, $db) ?? throw new SheetsNotFoundException('Table not found.', 'table.not_found');
}

function sheetsGetColumn(int $id, ?PDO $db = null): ?array
{
    $stmt = ($db ?? sheetsGetDb())->prepare('SELECT * FROM sheet_columns WHERE id = :id');
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : sheetsShapeColumn($row);
}

function sheetsRequireColumn(int $id, ?PDO $db = null): array
{
    return sheetsGetColumn($id, $db) ?? throw new SheetsNotFoundException('Column not found.', 'column.not_found');
}

/**
 * Owning workbook id of a table / column / row (for policy checks). 404 when the entity does not exist or its
 * workbook is trashed (unless $includeTrashed).
 */
function sheetsEntityWorkbookId(string $kind, int $id, bool $includeTrashed = false, ?PDO $db = null): int
{
    $sql = [
        'table' => 'SELECT t.workbook_id, w.trashed_at FROM sheet_tables t JOIN workbooks w ON w.id = t.workbook_id WHERE t.id = :id',
        'column' => 'SELECT t.workbook_id, w.trashed_at FROM sheet_columns c JOIN sheet_tables t ON t.id = c.table_id JOIN workbooks w ON w.id = t.workbook_id WHERE c.id = :id',
        'row' => 'SELECT t.workbook_id, w.trashed_at FROM sheet_rows r JOIN sheet_tables t ON t.id = r.table_id JOIN workbooks w ON w.id = t.workbook_id WHERE r.id = :id',
    ][$kind] ?? throw new InvalidArgumentException('Unknown entity kind.');
    $stmt = ($db ?? sheetsGetDb())->prepare($sql);
    $stmt->execute([':id' => $id]);
    $r = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($r === false || (!$includeTrashed && $r['trashed_at'] !== null)) {
        throw new SheetsNotFoundException(ucfirst($kind) . ' not found.', $kind . '.not_found');
    }
    return (int)$r['workbook_id'];
}

/** @return list<array<string,mixed>> tables in sort order, with column_count and row_count */
function sheetsListTables(int $workbookId, ?PDO $db = null): array
{
    $stmt = ($db ?? sheetsGetDb())->prepare(
        'SELECT t.*, (SELECT COUNT(*) FROM sheet_columns c WHERE c.table_id = t.id) AS column_count,
                (SELECT COUNT(*) FROM sheet_rows r WHERE r.table_id = t.id) AS row_count
         FROM sheet_tables t WHERE t.workbook_id = :w ORDER BY t.sort_order, t.id'
    );
    $stmt->execute([':w' => $workbookId]);
    return array_map('sheetsShapeTable', $stmt->fetchAll(PDO::FETCH_ASSOC));
}

/** @return list<array<string,mixed>> */
function sheetsListColumns(int $tableId, ?PDO $db = null): array
{
    $stmt = ($db ?? sheetsGetDb())->prepare('SELECT * FROM sheet_columns WHERE table_id = :t ORDER BY sort_order, id');
    $stmt->execute([':t' => $tableId]);
    return array_map('sheetsShapeColumn', $stmt->fetchAll(PDO::FETCH_ASSOC));
}

/**
 * @param list<int> $rowIds
 * @return array<int,array<int,string>> row_id => (column_id => value_text), columns in sort order
 */
function sheetsLoadRowCells(array $rowIds, PDO $db): array
{
    $out = array_fill_keys($rowIds, []);
    foreach (array_chunk($rowIds, 500) as $chunk) {
        $in = implode(',', array_map('intval', $chunk));
        $stmt = $db->query(
            "SELECT sc.row_id, sc.column_id, sc.value_text FROM sheet_cells sc JOIN sheet_columns c ON c.id = sc.column_id
             WHERE sc.row_id IN ($in) ORDER BY c.sort_order, c.id"
        );
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $out[(int)$c['row_id']][(int)$c['column_id']] = (string)$c['value_text'];
        }
    }
    return $out;
}

function sheetsGetRow(int $id, ?PDO $db = null): ?array
{
    $db = $db ?? sheetsGetDb();
    $stmt = $db->prepare('SELECT * FROM sheet_rows WHERE id = :id');
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : sheetsShapeRow($row, sheetsLoadRowCells([$id], $db)[$id]);
}

function sheetsRequireRow(int $id, ?PDO $db = null): array
{
    return sheetsGetRow($id, $db) ?? throw new SheetsNotFoundException('Row not found.', 'row.not_found');
}

/**
 * Rows in stored order (sort_order, id), or filtered/sorted by the personal query (see query.php).
 *
 * @param array{limit?:mixed,offset?:mixed,sort?:mixed,f?:mixed} $filters limit 1..1000 (default 200)
 * @return list<array<string,mixed>>
 */
function sheetsListRows(int $tableId, array $filters = [], ?PDO $db = null): array
{
    return sheetsQueryRows($tableId, $filters, $db)['rows'];
}

// ---------------------------------------------------------------- validation

function sheetsCleanName(mixed $v, string $field = 'name'): string
{
    $name = trim(is_scalar($v) ? (string)$v : '');
    if ($name === '' || mb_strlen($name) > SHEETS_MAX_NAME_LENGTH) {
        throw new SheetsValidationException("$field is required (max " . SHEETS_MAX_NAME_LENGTH . ' characters).', 'validation.invalid_' . $field);
    }
    return $name;
}

function sheetsCleanColumnType(mixed $v): string
{
    if (!is_string($v) || !in_array($v, SHEETS_COLUMN_TYPES, true)) {
        throw new SheetsValidationException('col_type must be one of: ' . implode(', ', SHEETS_COLUMN_TYPES) . '.', 'validation.invalid_col_type');
    }
    return $v;
}

/**
 * single_select options: a non-empty list of {label, slot} (label unique, slot integer 1..6). Accepts an array or a
 * JSON string. Every other type stores [].
 *
 * @return list<array{label:string,slot:int}>
 */
function sheetsNormalizeOptions(string $type, mixed $options): array
{
    if ($type !== 'single_select') {
        return [];
    }
    if (is_string($options)) {
        $options = json_decode($options, true);
    }
    if (is_array($options) && !array_is_list($options) && array_key_exists('options', $options)) {
        $options = $options['options']; // the stored object form {"options": [...], "footer": ...}
    }
    $bad = static fn(string $why): SheetsValidationException =>
        new SheetsValidationException("single_select options $why", 'validation.invalid_options');
    if (!is_array($options) || $options === [] || !array_is_list($options)) {
        throw $bad('must be a non-empty JSON array of {label, slot}.');
    }
    if (count($options) > SHEETS_MAX_SELECT_OPTIONS) {
        throw $bad('are limited to ' . SHEETS_MAX_SELECT_OPTIONS . '.');
    }
    $out = [];
    $seen = [];
    foreach ($options as $o) {
        $label = is_array($o) && is_string($o['label'] ?? null) ? trim($o['label']) : '';
        $slot = is_array($o) ? ($o['slot'] ?? null) : null;
        if ($label === '' || mb_strlen($label) > SHEETS_MAX_OPTION_LABEL) {
            throw $bad('need a label (max ' . SHEETS_MAX_OPTION_LABEL . ' characters).');
        }
        if (!is_int($slot) || $slot < 1 || $slot > 6) {
            throw $bad('need an integer slot from 1 to 6.');
        }
        if (isset($seen[$label])) {
            throw $bad('labels must be unique.');
        }
        $seen[$label] = true;
        $out[] = ['label' => $label, 'slot' => $slot];
    }
    return $out;
}

/**
 * Formula for column $self (see formula.php): '' / null => NULL (no formula), else the validated stored form with
 * id-keyed references. 400 validation.invalid_formula with the exact VISUAL-SPEC §6.5 message otherwise.
 *
 * @param array{id:?int,name:string,col_type:string} $self
 */
function sheetsNormalizeFormula(mixed $v, array $columns = [], array $self = ['id' => null, 'name' => '', 'col_type' => 'number']): ?string
{
    if ($v === null || (is_string($v) && trim($v) === '')) {
        return null;
    }
    return sheetsFormulaCompile($v, $columns, $self)['formula'];
}

/**
 * Type-check one cell value for $column and return its stored text. Empty (''/null) is valid for every type.
 *   text: string <= 10000 chars · number: finite decimal · date: YYYY-MM-DD · checkbox: 0/1/true/false
 *   single_select: exactly one option label
 */
function sheetsNormalizeCellValue(array $column, mixed $value): string
{
    $type = $column['col_type'];
    $fail = static fn(string $why): SheetsValidationException => new SheetsValidationException(
        "Invalid value for column \"{$column['name']}\": $why",
        'validation.invalid_cell',
        ['column_id' => $column['id'], 'column_slug' => $column['slug'], 'col_type' => $type]
    );
    if ($value === null) {
        return '';
    }
    if ($type === 'checkbox' && is_bool($value)) {
        return $value ? '1' : '0';
    }
    if (is_float($value)) {
        if (!is_finite($value)) {
            throw $fail('numbers must be finite.');
        }
        $value = rtrim(rtrim(number_format($value, 14, '.', ''), '0'), '.');
    }
    if (!is_string($value) && !is_int($value)) {
        throw $fail('expected a string.');
    }
    $s = (string)$value;
    if ($type === 'text') {
        if (mb_strlen($s) > SHEETS_MAX_CELL_TEXT) {
            throw $fail('text is limited to ' . SHEETS_MAX_CELL_TEXT . ' characters.');
        }
        return $s;
    }
    $s = trim($s);
    if ($s === '') {
        return '';
    }
    switch ($type) {
        case 'number':
            if (preg_match('/^[+-]?(?:\d+(?:\.\d*)?|\.\d+)$/', $s) !== 1 || strlen($s) > 64) {
                throw $fail('expected a number such as -12 or 3.5.');
            }
            return $s;
        case 'date':
            if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m) !== 1 || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
                throw $fail('expected a date as YYYY-MM-DD.');
            }
            return $s;
        case 'checkbox':
            if ($s !== '0' && $s !== '1') {
                throw $fail('expected 0, 1, true or false.');
            }
            return $s;
        default: // single_select
            if (!in_array($s, array_column($column['options'], 'label'), true)) {
                throw $fail('not one of the column options.');
            }
            return $s;
    }
}

/**
 * Resolve a {column_id|column_slug: value} patch against the table's columns and normalise every value.
 *
 * @return array<int,string> column_id => stored text
 */
function sheetsResolveCellPatch(int $tableId, mixed $cells, PDO $db): array
{
    if (!is_array($cells)) {
        throw new SheetsValidationException('cells must be an object of {column_id or column_slug: value}.', 'validation.invalid_cells');
    }
    $byId = [];
    $bySlug = [];
    foreach (sheetsListColumns($tableId, $db) as $c) {
        $byId[$c['id']] = $c;
        $bySlug[$c['slug']] = $c;
    }
    $out = [];
    foreach ($cells as $key => $value) {
        $col = is_int($key) || ctype_digit((string)$key) ? ($byId[(int)$key] ?? null) : ($bySlug[(string)$key] ?? null);
        if ($col === null) {
            throw new SheetsValidationException("Unknown column \"$key\" for this table.", 'validation.unknown_column', ['column' => (string)$key]);
        }
        if ($col['formula'] !== null) {
            throw new SheetsValidationException(
                "\"{$col['name']}\" is a formula column; its cells are computed and read-only.",
                'formula.read_only',
                ['column_id' => $col['id'], 'column_slug' => $col['slug']],
                422
            );
        }
        $out[$col['id']] = sheetsNormalizeCellValue($col, $value);
    }
    return $out;
}

/** @param array<int,string> $patch */
function sheetsWriteCells(int $rowId, array $patch, PDO $db): void
{
    $stmt = $db->prepare(
        'INSERT INTO sheet_cells (row_id, column_id, value_text, created_at, updated_at) VALUES (:r, :c, :v, :n, :n)
         ON CONFLICT(row_id, column_id) DO UPDATE SET value_text = excluded.value_text, updated_at = excluded.updated_at'
    );
    $now = sheetsUtcNow();
    foreach ($patch as $colId => $value) {
        $stmt->execute([':r' => $rowId, ':c' => $colId, ':v' => $value, ':n' => $now]);
    }
}

// ---------------------------------------------------------------- tables (structural)

function sheetsTableSlugTaken(int $workbookId, string $slug, ?int $exceptId, PDO $db): bool
{
    $stmt = $db->prepare('SELECT 1 FROM sheet_tables WHERE workbook_id = :w AND slug = :s AND id != :x');
    $stmt->execute([':w' => $workbookId, ':s' => $slug, ':x' => $exceptId ?? 0]);
    return $stmt->fetchColumn() !== false;
}

/**
 * Create a table at the end of the workbook. Fields: name (required), slug (default from name), expected_version.
 *
 * @return array{workbook: array, table: array, revision: array}
 */
function sheetsCreateTable(int $workbookId, array $data, int $userId, ?PDO $db = null): array
{
    $db = $db ?? sheetsGetDb();
    $name = sheetsCleanName($data['name'] ?? '');
    $explicit = isset($data['slug']) && $data['slug'] !== '';
    $slug = $explicit ? sheetsValidateSlug($data['slug']) : sheetsSlugify($name, 'table');
    $out = sheetsStructuralWrite($workbookId, $data, $userId, $db, 'Added table "' . $name . '"', function () use ($db, $workbookId, $name, $slug, $explicit): int {
        if ($explicit && sheetsTableSlugTaken($workbookId, $slug, null, $db)) {
            throw new SheetsConflictException('A table with this slug already exists in the workbook.', 'table.slug_exists');
        }
        $slug = sheetsUniqueSlug($slug, static fn(string $s): bool => sheetsTableSlugTaken($workbookId, $s, null, $db));
        $now = sheetsUtcNow();
        $db->prepare(
            'INSERT INTO sheet_tables (workbook_id, slug, name, sort_order, created_at, updated_at)
             VALUES (:w, :s, :n, (SELECT COALESCE(MAX(sort_order), 0) + 1 FROM sheet_tables WHERE workbook_id = :w), :t, :t)'
        )->execute([':w' => $workbookId, ':s' => $slug, ':n' => $name, ':t' => $now]);
        return (int)$db->lastInsertId();
    });
    return ['workbook' => $out['workbook'], 'table' => sheetsRequireTable($out['result'], $db), 'revision' => $out['revision']];
}

/**
 * Rename / re-slug / re-order a table. Fields: name, slug, sort_order (integer), expected_version.
 *
 * @return array{workbook: array, table: array, revision: array}
 */
function sheetsUpdateTable(int $tableId, array $data, int $userId, ?PDO $db = null): array
{
    $db = $db ?? sheetsGetDb();
    $table = sheetsRequireTable($tableId, $db);
    $sets = [];
    if (array_key_exists('name', $data)) {
        $sets['name'] = sheetsCleanName($data['name']);
    }
    if (isset($data['slug']) && $data['slug'] !== '') {
        $sets['slug'] = sheetsValidateSlug($data['slug']);
    }
    if (array_key_exists('sort_order', $data)) {
        $so = $data['sort_order'];
        if (!is_int($so) && !(is_string($so) && preg_match('/^-?\d{1,9}$/', $so) === 1)) {
            throw new SheetsValidationException('sort_order must be an integer.', 'validation.invalid_sort_order');
        }
        $sets['sort_order'] = (int)$so;
    }
    if ($sets === []) {
        sheetsExpectedVersion($data);
        throw new SheetsValidationException('Nothing to update (name, slug, sort_order).', 'validation.no_changes');
    }
    $out = sheetsStructuralWrite($table['workbook_id'], $data, $userId, $db, 'Updated table "' . ($sets['name'] ?? $table['name']) . '"', function () use ($db, $table, $sets): void {
        if (isset($sets['slug']) && sheetsTableSlugTaken($table['workbook_id'], $sets['slug'], $table['id'], $db)) {
            throw new SheetsConflictException('A table with this slug already exists in the workbook.', 'table.slug_exists');
        }
        $assign = implode(', ', array_map(static fn(string $k): string => "$k = :$k", array_keys($sets)));
        $params = [':id' => $table['id'], ':now' => sheetsUtcNow()];
        foreach ($sets as $k => $v) {
            $params[":$k"] = $v;
        }
        $db->prepare("UPDATE sheet_tables SET $assign, updated_at = :now WHERE id = :id")->execute($params);
    });
    return ['workbook' => $out['workbook'], 'table' => sheetsRequireTable($tableId, $db), 'revision' => $out['revision']];
}

/**
 * Delete a table with its columns, rows and cells. Requires expected_version (workbook).
 *
 * @return array{workbook: array, table: array, revision: array, deleted_rows: int}
 */
function sheetsDeleteTable(int $tableId, array $data, int $userId, ?PDO $db = null): array
{
    $db = $db ?? sheetsGetDb();
    $table = sheetsRequireTable($tableId, $db);
    $out = sheetsStructuralWrite($table['workbook_id'], $data, $userId, $db, 'Deleted table "' . $table['name'] . '"', function () use ($db, $tableId): int {
        $count = $db->prepare('SELECT COUNT(*) FROM sheet_rows WHERE table_id = :t');
        $count->execute([':t' => $tableId]);
        $rows = (int)$count->fetchColumn();
        $db->prepare('DELETE FROM sheet_cells WHERE row_id IN (SELECT id FROM sheet_rows WHERE table_id = :t)')->execute([':t' => $tableId]);
        $db->prepare('DELETE FROM sheet_rows WHERE table_id = :t')->execute([':t' => $tableId]);
        $db->prepare('DELETE FROM sheet_columns WHERE table_id = :t')->execute([':t' => $tableId]);
        $db->prepare('DELETE FROM sheet_tables WHERE id = :t')->execute([':t' => $tableId]);
        return $rows;
    }, 'deleting table ' . $table['name']);
    return ['workbook' => $out['workbook'], 'table' => $table, 'revision' => $out['revision'], 'deleted_rows' => $out['result'],
        'revision_before' => $out['revision_before']];
}

// ---------------------------------------------------------------- columns (structural)

function sheetsColumnSlugTaken(int $tableId, string $slug, ?int $exceptId, PDO $db): bool
{
    $stmt = $db->prepare('SELECT 1 FROM sheet_columns WHERE table_id = :t AND slug = :s AND id != :x');
    $stmt->execute([':t' => $tableId, ':s' => $slug, ':x' => $exceptId ?? 0]);
    return $stmt->fetchColumn() !== false;
}

/**
 * Append a column and backfill an empty cell on every existing row (a formula column is then evaluated for every
 * row). Fields: name (required), slug, col_type (default text), options (single_select only), footer
 * (sum|count|average|min|max, valid for the type), formula (validated, stored id-keyed; never on single_select),
 * expected_version (workbook).
 *
 * @return array{workbook: array, column: array, revision: array, backfilled_rows: int}
 */
function sheetsCreateColumn(int $tableId, array $data, int $userId, ?PDO $db = null): array
{
    $db = $db ?? sheetsGetDb();
    $table = sheetsRequireTable($tableId, $db);
    $name = sheetsCleanName($data['name'] ?? '');
    $type = sheetsCleanColumnType($data['col_type'] ?? 'text');
    $options = sheetsNormalizeOptions($type, $data['options'] ?? $data['options_json'] ?? null);
    $footer = sheetsNormalizeFooter($type, $data['footer'] ?? null);
    $formula = sheetsNormalizeFormula($data['formula'] ?? null, sheetsListColumns($tableId, $db), ['id' => null, 'name' => $name, 'col_type' => $type]);
    $explicit = isset($data['slug']) && $data['slug'] !== '';
    $slug = $explicit ? sheetsValidateSlug($data['slug']) : sheetsSlugify($name, 'column');
    $out = sheetsStructuralWrite($table['workbook_id'], $data, $userId, $db, 'Added column "' . $name . '" to "' . $table['name'] . '"',
        function () use ($db, $tableId, $name, $type, $options, $footer, $formula, $slug, $explicit): array {
            if ($explicit && sheetsColumnSlugTaken($tableId, $slug, null, $db)) {
                throw new SheetsConflictException('A column with this slug already exists in the table.', 'column.slug_exists');
            }
            $slug = sheetsUniqueSlug($slug, static fn(string $s): bool => sheetsColumnSlugTaken($tableId, $s, null, $db));
            $now = sheetsUtcNow();
            $db->prepare(
                'INSERT INTO sheet_columns (table_id, slug, name, col_type, options_json, sort_order, formula, created_at, updated_at)
                 VALUES (:t, :s, :n, :ty, :o, (SELECT COALESCE(MAX(sort_order), 0) + 1 FROM sheet_columns WHERE table_id = :t), :f, :now, :now)'
            )->execute([':t' => $tableId, ':s' => $slug, ':n' => $name, ':ty' => $type, ':o' => sheetsEncodeColumnOptions($options, $footer), ':f' => $formula, ':now' => $now]);
            $colId = (int)$db->lastInsertId();
            $fill = $db->prepare(
                "INSERT INTO sheet_cells (row_id, column_id, value_text, created_at, updated_at)
                 SELECT id, :c, '', :now, :now FROM sheet_rows WHERE table_id = :t"
            );
            $fill->execute([':c' => $colId, ':now' => $now, ':t' => $tableId]);
            if ($formula !== null) {
                sheetsFormulaRecompute($tableId, null, $db);
            }
            return [$colId, $fill->rowCount()];
        }, $formula === null ? null : 'adding formula column ' . $name);
    [$colId, $backfilled] = $out['result'];
    return ['workbook' => $out['workbook'], 'column' => sheetsRequireColumn($colId, $db), 'revision' => $out['revision'], 'backfilled_rows' => $backfilled,
        'revision_before' => $out['revision_before']];
}

/**
 * Update a column: name, slug, col_type, options, footer, formula, sort_order. Changing type or options re-validates
 * the existing cells of a plain column: incompatible values are a 409 column.incompatible_values (with a count)
 * unless clear_invalid is true, in which case they are blanked and those rows' versions bump. A formula change
 * (or a type / options change) recomputes every formula cell of the table; formula => null keeps the current values
 * as plain ones. A footer no longer valid for a new type is dropped. Requires expected_version (workbook).
 *
 * @return array{workbook: array, column: array, revision: array, cleared_cells: int}
 */
function sheetsUpdateColumn(int $columnId, array $data, int $userId, ?PDO $db = null): array
{
    $db = $db ?? sheetsGetDb();
    $col = sheetsRequireColumn($columnId, $db);
    $table = sheetsRequireTable($col['table_id'], $db);
    $next = $col;
    $changed = [];
    if (array_key_exists('name', $data)) {
        $next['name'] = sheetsCleanName($data['name']);
        $changed[] = 'name';
    }
    if (isset($data['slug']) && $data['slug'] !== '') {
        $next['slug'] = sheetsValidateSlug($data['slug']);
        $changed[] = 'slug';
    }
    if (array_key_exists('col_type', $data)) {
        $next['col_type'] = sheetsCleanColumnType($data['col_type']);
        $changed[] = 'col_type';
    }
    $optionsGiven = array_key_exists('options', $data) || array_key_exists('options_json', $data);
    if ($optionsGiven || $next['col_type'] !== $col['col_type']) {
        $raw = $optionsGiven ? ($data['options'] ?? $data['options_json'] ?? null) : $col['options'];
        $next['options'] = sheetsNormalizeOptions($next['col_type'], $raw);
        $changed[] = 'options';
    }
    if (array_key_exists('footer', $data)) {
        $next['footer'] = sheetsNormalizeFooter($next['col_type'], $data['footer']);
        $changed[] = 'footer';
    } elseif ($next['footer'] !== null && !in_array($next['footer'], SHEETS_FOOTER_BY_TYPE[$next['col_type']], true)) {
        $next['footer'] = null;
        $changed[] = 'footer';
    }
    $columns = sheetsListColumns($col['table_id'], $db);
    $self = ['id' => $col['id'], 'name' => $next['name'], 'col_type' => $next['col_type']];
    if (array_key_exists('formula', $data)) {
        $next['formula'] = sheetsNormalizeFormula($data['formula'], $columns, $self);
        $changed[] = 'formula';
    } elseif ($next['formula'] !== null && $next['col_type'] === 'single_select') {
        throw new SheetsFormulaException(SHEETS_FORMULA_MSG_SELECT, 'select_result');
    }
    if (array_key_exists('sort_order', $data)) {
        $so = $data['sort_order'];
        if (!is_int($so) && !(is_string($so) && preg_match('/^-?\d{1,9}$/', $so) === 1)) {
            throw new SheetsValidationException('sort_order must be an integer.', 'validation.invalid_sort_order');
        }
        $next['sort_order'] = (int)$so;
        $changed[] = 'sort_order';
    }
    if ($changed === []) {
        sheetsExpectedVersion($data);
        throw new SheetsValidationException('Nothing to update (name, slug, col_type, options, footer, formula, sort_order).', 'validation.no_changes');
    }
    $clearInvalid = sheetsInputBool($data['clear_invalid'] ?? false);
    $retyped = $next['col_type'] !== $col['col_type'] || $next['options'] !== $col['options'];
    // Formula cells are recomputed, not re-validated.
    $revalidate = $retyped && $next['formula'] === null;
    $recompute = $retyped || in_array('formula', $changed, true);
    $risky = sheetsColumnUpdateRisk($col, $next, $changed, $db);
    $out = sheetsStructuralWrite($table['workbook_id'], $data, $userId, $db, 'Updated column "' . $next['name'] . '" in "' . $table['name'] . '"',
        function () use ($db, $col, $next, $revalidate, $recompute, $clearInvalid): int {
            if ($next['slug'] !== $col['slug'] && sheetsColumnSlugTaken($col['table_id'], $next['slug'], $col['id'], $db)) {
                throw new SheetsConflictException('A column with this slug already exists in the table.', 'column.slug_exists');
            }
            $cleared = $revalidate ? sheetsRevalidateColumnCells($next, $clearInvalid, $db) : 0;
            $db->prepare(
                'UPDATE sheet_columns SET name = :n, slug = :s, col_type = :ty, options_json = :o, formula = :f, sort_order = :so, updated_at = :now
                 WHERE id = :id'
            )->execute([
                ':n' => $next['name'], ':s' => $next['slug'], ':ty' => $next['col_type'], ':o' => sheetsEncodeColumnOptions($next['options'], $next['footer']),
                ':f' => $next['formula'], ':so' => $next['sort_order'], ':now' => sheetsUtcNow(), ':id' => $col['id'],
            ]);
            if ($recompute) {
                sheetsFormulaRecompute($col['table_id'], null, $db);
            }
            return $cleared;
        }, $risky);
    return ['workbook' => $out['workbook'], 'column' => sheetsRequireColumn($columnId, $db), 'revision' => $out['revision'], 'cleared_cells' => $out['result'], 'changed' => $changed,
        'revision_before' => $out['revision_before']];
}

/**
 * The B5 "before" operation of a column update (VISUAL-SPEC §8.1 item 2), or null when the update is not risky: a type
 * change ("changing Amount to Text"), a formula create/change ("changing the formula of Weighted"), or removing Select
 * options that cells still use ("removing options from Status"). Renames, footers, moves and formula removal (which
 * keeps the values) are not risky.
 */
function sheetsColumnUpdateRisk(array $col, array $next, array $changed, PDO $db): ?string
{
    if ($next['col_type'] !== $col['col_type']) {
        return 'changing ' . $col['name'] . ' to ' . SHEETS_COLUMN_TYPE_LABELS[$next['col_type']];
    }
    if (in_array('formula', $changed, true) && $next['formula'] !== null && $next['formula'] !== $col['formula']) {
        return 'changing the formula of ' . $col['name'];
    }
    $removed = array_values(array_diff(array_column($col['options'], 'label'), array_column($next['options'], 'label')));
    if ($removed !== [] && $col['formula'] === null) {
        $in = implode(', ', array_fill(0, count($removed), '?'));
        $stmt = $db->prepare("SELECT COUNT(*) FROM sheet_cells WHERE column_id = ? AND value_text IN ($in)");
        $stmt->execute([$col['id'], ...$removed]);
        if ((int)$stmt->fetchColumn() > 0) {
            return 'removing options from ' . $col['name'];
        }
    }
    return null;
}

/** Re-normalise every non-empty cell of a column under its new definition. Returns how many cells were blanked. */
function sheetsRevalidateColumnCells(array $column, bool $clearInvalid, PDO $db): int
{
    $stmt = $db->prepare("SELECT id, row_id, value_text FROM sheet_cells WHERE column_id = :c AND value_text != ''");
    $stmt->execute([':c' => $column['id']]);
    $fix = [];
    $invalid = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $cell) {
        try {
            $v = sheetsNormalizeCellValue($column, $cell['value_text']);
        } catch (SheetsValidationException) {
            $invalid[] = $cell;
            continue;
        }
        if ($v !== $cell['value_text']) {
            $fix[] = $cell + ['new' => $v];
        }
    }
    if ($invalid !== [] && !$clearInvalid) {
        throw new SheetsConflictException(
            count($invalid) . ' existing value(s) do not fit the new column type or options. Pass clear_invalid=true to blank them.',
            'column.incompatible_values',
            [],
            ['invalid_count' => count($invalid), 'column_id' => $column['id']]
        );
    }
    $upd = $db->prepare('UPDATE sheet_cells SET value_text = :v, updated_at = :n WHERE id = :id');
    $bump = $db->prepare('UPDATE sheet_rows SET version = version + 1, updated_at = :n WHERE id = :id');
    $now = sheetsUtcNow();
    foreach (array_merge($fix, array_map(static fn(array $c): array => $c + ['new' => ''], $invalid)) as $c) {
        $upd->execute([':v' => $c['new'], ':n' => $now, ':id' => $c['id']]);
        $bump->execute([':n' => $now, ':id' => $c['row_id']]);
    }
    return count($invalid);
}

/**
 * Delete a column and its cells; formula cells that referenced it are recomputed (to empty). Requires
 * expected_version (workbook).
 *
 * @return array{workbook: array, column: array, revision: array}
 */
function sheetsDeleteColumn(int $columnId, array $data, int $userId, ?PDO $db = null): array
{
    $db = $db ?? sheetsGetDb();
    $col = sheetsRequireColumn($columnId, $db);
    $table = sheetsRequireTable($col['table_id'], $db);
    $out = sheetsStructuralWrite($table['workbook_id'], $data, $userId, $db, 'Deleted column "' . $col['name'] . '" from "' . $table['name'] . '"',
        function () use ($db, $columnId, $col): void {
            $db->prepare('DELETE FROM sheet_cells WHERE column_id = :c')->execute([':c' => $columnId]);
            $db->prepare('DELETE FROM sheet_columns WHERE id = :c')->execute([':c' => $columnId]);
            sheetsFormulaRecompute($col['table_id'], null, $db); // formulas that used it now store '' ("was deleted")
        }, 'deleting column ' . $col['name']);
    return ['workbook' => $out['workbook'], 'column' => $col, 'revision' => $out['revision'], 'revision_before' => $out['revision_before']];
}

// ---------------------------------------------------------------- rows (row-level lock)

/** 409 row.version_conflict carrying the live row (id, version, cells). */
function sheetsRowConflict(int $rowId, int $expected, PDO $db): SheetsConflictException
{
    $live = sheetsRequireRow($rowId, $db);
    return new SheetsConflictException(
        'Row has been changed since you loaded it.',
        'row.version_conflict',
        ['row' => $live, 'current_version' => $live['version']],
        ['expected_version' => $expected, 'current_version' => $live['version']]
    );
}

/**
 * Append a row at version 1 with an empty cell for every column, then apply optional initial `cells` and evaluate
 * the formula columns. A cell for a formula column is a 422 formula.read_only.
 * Bumps workbook updated_at/updated_by only (not its version). No expected_version needed.
 */
function sheetsCreateRow(int $tableId, array $data, int $userId, ?PDO $db = null): array
{
    $db = $db ?? sheetsGetDb();
    $table = sheetsRequireTable($tableId, $db);
    return sheetsTransaction($db, function () use ($db, $table, $data, $userId): array {
        sheetsTouchWorkbook($table['workbook_id'], $userId, $db);
        $patch = sheetsResolveCellPatch($table['id'], $data['cells'] ?? [], $db);
        $now = sheetsUtcNow();
        $db->prepare(
            'INSERT INTO sheet_rows (table_id, sort_order, version, created_at, updated_at)
             VALUES (:t, (SELECT COALESCE(MAX(sort_order), 0) + 1 FROM sheet_rows WHERE table_id = :t), 1, :n, :n)'
        )->execute([':t' => $table['id'], ':n' => $now]);
        $rowId = (int)$db->lastInsertId();
        $db->prepare(
            "INSERT INTO sheet_cells (row_id, column_id, value_text, created_at, updated_at)
             SELECT :r, id, '', :n, :n FROM sheet_columns WHERE table_id = :t"
        )->execute([':r' => $rowId, ':n' => $now, ':t' => $table['id']]);
        sheetsWriteCells($rowId, $patch, $db);
        sheetsFormulaRecompute($table['id'], [$rowId], $db);
        sheetsFtsSyncRow($rowId, $db);
        return sheetsRequireRow($rowId, $db);
    });
}

/**
 * Patch a row's cells under its own optimistic lock. Requires expected_version == row version; a mismatch is a
 * 409 row.version_conflict with the live row and nothing is written. Success bumps the row version only; the
 * workbook gets updated_at/updated_by but keeps its version. A workbook lease never blocks this. The row's formula
 * cells are recomputed; writing one directly is a 422 formula.read_only.
 *
 * @return array row
 */
function sheetsUpdateRow(int $rowId, array $data, int $userId, ?PDO $db = null): array
{
    $db = $db ?? sheetsGetDb();
    $expected = sheetsExpectedVersion($data);
    if (!isset($data['cells']) || !is_array($data['cells']) || $data['cells'] === []) {
        throw new SheetsValidationException('cells must be a non-empty object of {column_id or column_slug: value}.', 'validation.invalid_cells');
    }
    return sheetsTransaction($db, function () use ($db, $rowId, $expected, $data, $userId): array {
        // Version bump first: takes the write lock and decides the race atomically.
        $stmt = $db->prepare('UPDATE sheet_rows SET version = version + 1, updated_at = :n WHERE id = :id AND version = :v');
        $stmt->execute([':n' => sheetsUtcNow(), ':id' => $rowId, ':v' => $expected]);
        if ($stmt->rowCount() !== 1) {
            sheetsEntityWorkbookId('row', $rowId, false, $db);
            throw sheetsRowConflict($rowId, $expected, $db);
        }
        $row = sheetsRequireRow($rowId, $db);
        $workbookId = sheetsEntityWorkbookId('row', $rowId, true, $db);
        sheetsTouchWorkbook($workbookId, $userId, $db);
        sheetsWriteCells($rowId, sheetsResolveCellPatch($row['table_id'], $data['cells'], $db), $db);
        sheetsFormulaRecompute($row['table_id'], [$rowId], $db);
        sheetsFtsSyncRow($rowId, $db);
        return sheetsRequireRow($rowId, $db);
    });
}

/** Delete a row and its cells. Requires expected_version == row version (409 row.version_conflict otherwise). */
function sheetsDeleteRow(int $rowId, array $data, int $userId, ?PDO $db = null): array
{
    $db = $db ?? sheetsGetDb();
    $expected = sheetsExpectedVersion($data);
    return sheetsTransaction($db, function () use ($db, $rowId, $expected, $userId): array {
        $workbookId = sheetsEntityWorkbookId('row', $rowId, true, $db);
        sheetsTouchWorkbook($workbookId, $userId, $db);
        $row = sheetsRequireRow($rowId, $db);
        if ($row['version'] !== $expected) {
            throw sheetsRowConflict($rowId, $expected, $db);
        }
        $db->prepare('DELETE FROM sheet_cells WHERE row_id = :r')->execute([':r' => $rowId]);
        $db->prepare('DELETE FROM sheet_rows WHERE id = :r')->execute([':r' => $rowId]);
        sheetsFtsSyncRow($rowId, $db);
        return $row;
    });
}
