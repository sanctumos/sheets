<?php
// Sanctum Sheets - personal grid query: one-key sort + per-column filters over a whole table (VISUAL-SPEC §5.9, §5.15).
//
// Wire format (GET list-rows.php; every part optional, personal, never persisted, never bumps any version):
//   sort=<slug|column_id>         ascending; sort=-<slug|column_id> descending. One key only.
//   f=<slug>:<op>[:<value>]       one condition per column; repeated f= params are ANDed (f[]= is accepted too).
//     text           contains:<text>                           case-insensitive substring
//     number         eq|ne|lt|gt:<number> · empty
//     date           before|after:<YYYY-MM-DD> · between:<YYYY-MM-DD>,<YYYY-MM-DD> (inclusive) · empty
//     checkbox       checked · unchecked                        unchecked = empty or 0
//     single_select  any:<label>,<label>,…                      a literal comma inside a label is written \,
//   e.g. list-rows.php?table_id=7&sort=-close&f=status:any:Won,Lost&f=amount:gt:1000
// Formula columns filter and sort by their col_type (the result type) over the stored cell value; nothing is
// evaluated here. Empty cells match only `empty` / `unchecked`. Sort: numbers numerically, dates as ISO strings,
// checkbox 0/1 (empty = 0), text/select case-insensitively; empties last in both directions; ties by
// sort_order, id. Filtering and sorting run in SQL over the whole table; limit/offset window the matched set.
// Errors: 400 validation.invalid_sort (unknown column, several keys) · 400 validation.invalid_filter (unknown
// slug, op not valid for the column type, bad value, same column twice).

require_once __DIR__ . '/tables.php';

const SHEETS_FILTER_OPS = [
    'text' => ['contains'],
    'number' => ['eq', 'ne', 'lt', 'gt', 'empty'],
    'date' => ['before', 'after', 'between', 'empty'],
    'checkbox' => ['checked', 'unchecked'],
    'single_select' => ['any'],
];
const SHEETS_QUERY_DEFAULT_LIMIT = 200;
const SHEETS_QUERY_MAX_LIMIT = 1000;

/**
 * Every value of a (possibly repeated) query-string key, in order. PHP's $_GET keeps only the last `f=`, so the raw
 * query string is read instead. `name=` and `name[]=` / `name[n]=` are both accepted.
 *
 * @return list<string>
 */
function sheetsQueryStringList(string $queryString, string $name): array
{
    $out = [];
    foreach (explode('&', $queryString) as $pair) {
        if ($pair === '') {
            continue;
        }
        [$k, $v] = array_pad(explode('=', $pair, 2), 2, '');
        $k = urldecode($k);
        if ($k === $name || preg_match('/^' . preg_quote($name, '/') . '\[\d*\]$/', $k) === 1) {
            $out[] = urldecode($v);
        }
    }
    return $out;
}

/** SQL helpers: sheets_fold (Unicode lower-case) and sheets_num (numeric value or NULL). */
function sheetsQueryRegisterFunctions(PDO $db): void
{
    $flags = PDO::SQLITE_DETERMINISTIC;
    $db->sqliteCreateFunction('sheets_fold', static fn($v): ?string => $v === null ? null : mb_strtolower((string)$v, 'UTF-8'), 1, $flags);
    $db->sqliteCreateFunction('sheets_num', static fn($v): ?float => is_numeric($v) ? (float)$v : null, 1, $flags);
}

function sheetsQueryIsNumber(string $s): bool
{
    return strlen($s) <= 64 && preg_match('/^[+-]?(?:\d+(?:\.\d*)?|\.\d+)$/', $s) === 1;
}

function sheetsQueryIsDate(string $s): bool
{
    return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m) === 1 && checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
}

/**
 * @param list<array<string,mixed>> $columns
 * @return array{column: array<string,mixed>, desc: bool}|null
 */
function sheetsParseSort(mixed $sort, array $columns): ?array
{
    if ($sort === null || $sort === '') {
        return null;
    }
    $bad = static fn(string $why): SheetsValidationException => new SheetsValidationException("Invalid sort: $why", 'validation.invalid_sort');
    if (!is_string($sort)) {
        throw $bad('expected one column slug or id, optionally prefixed with -.');
    }
    $desc = str_starts_with($sort, '-');
    $key = strtolower(trim($desc ? substr($sort, 1) : $sort));
    if (str_contains($key, ',')) {
        throw $bad('only one sort key is allowed.');
    }
    foreach ($columns as $c) {
        if ($c['slug'] === $key) {
            return ['column' => $c, 'desc' => $desc];
        }
    }
    foreach ($columns as $c) {
        if (ctype_digit($key) && $c['id'] === (int)$key) {
            return ['column' => $c, 'desc' => $desc];
        }
    }
    throw $bad("unknown column \"$key\".");
}

/**
 * Parse `slug:op[:value]` conditions (string or list of strings) against the table's columns.
 *
 * @param list<array<string,mixed>> $columns
 * @return list<array{column: array<string,mixed>, op: string, value: mixed}>
 */
function sheetsParseFilters(mixed $raw, array $columns): array
{
    if ($raw === null || $raw === '' || $raw === []) {
        return [];
    }
    $list = is_array($raw) ? array_values($raw) : [$raw];
    $bySlug = array_column($columns, null, 'slug');
    $out = [];
    $seen = [];
    foreach ($list as $cond) {
        $bad = static fn(string $why, array $d = []): SheetsValidationException =>
            new SheetsValidationException("Invalid filter: $why", 'validation.invalid_filter', $d);
        if (!is_string($cond) || trim($cond) === '') {
            throw $bad('expected slug:op[:value].');
        }
        $parts = explode(':', $cond, 3);
        $slug = strtolower(trim($parts[0]));
        $op = strtolower(trim($parts[1] ?? ''));
        $value = $parts[2] ?? '';
        $col = $bySlug[$slug] ?? throw $bad("unknown column \"$slug\".", ['column' => $slug]);
        if (isset($seen[$slug])) {
            throw $bad("one condition per column (\"$slug\" given twice).", ['column' => $slug]);
        }
        $seen[$slug] = true;
        $type = $col['col_type'];
        if (!in_array($op, SHEETS_FILTER_OPS[$type], true)) {
            throw $bad("\"$op\" is not a filter for $type column \"$slug\" (use " . implode(', ', SHEETS_FILTER_OPS[$type]) . ').',
                ['column' => $slug, 'op' => $op, 'col_type' => $type]);
        }
        $d = ['column' => $slug, 'op' => $op];
        $value = match ($op) {
            'contains' => trim($value) !== '' ? trim($value) : throw $bad('contains needs some text.', $d),
            'eq', 'ne', 'lt', 'gt' => sheetsQueryIsNumber(trim($value)) ? trim($value) : throw $bad("$op needs a number.", $d),
            'before', 'after' => sheetsQueryIsDate(trim($value)) ? trim($value) : throw $bad("$op needs a date as YYYY-MM-DD.", $d),
            'between' => sheetsParseDateRange($value) ?? throw $bad('between needs YYYY-MM-DD,YYYY-MM-DD (start <= end).', $d),
            'any' => sheetsParseLabelList($value) ?: throw $bad('any needs one or more comma-separated labels.', $d),
            default => trim($value) === '' ? null : throw $bad("$op takes no value.", $d), // empty, checked, unchecked
        };
        $out[] = ['column' => $col, 'op' => $op, 'value' => $value];
    }
    return $out;
}

/** @return array{0:string,1:string}|null */
function sheetsParseDateRange(string $value): ?array
{
    $p = array_map('trim', explode(',', $value));
    if (count($p) !== 2 || !sheetsQueryIsDate($p[0]) || !sheetsQueryIsDate($p[1]) || $p[0] > $p[1]) {
        return null;
    }
    return [$p[0], $p[1]];
}

/** Comma-separated labels; `\,` is a literal comma. @return list<string> */
function sheetsParseLabelList(string $value): array
{
    $out = [];
    foreach (preg_split('/(?<!\\\\),/', $value) ?: [] as $label) {
        $label = trim(str_replace('\\,', ',', $label));
        if ($label !== '') {
            $out[] = $label;
        }
    }
    return array_values(array_unique($out));
}

/** SQL condition for one parsed filter over cell expression $v; binds into $bind. */
function sheetsFilterSql(array $f, string $v, int $i, array &$bind): string
{
    $p = ":f{$i}";
    switch ($f['op']) {
        case 'contains':
            $bind[$p] = mb_strtolower($f['value'], 'UTF-8');
            return "instr(sheets_fold($v), $p) > 0";
        case 'eq':
        case 'ne':
        case 'lt':
        case 'gt':
            $bind[$p] = $f['value'];
            $cmp = ['eq' => '=', 'ne' => '<>', 'lt' => '<', 'gt' => '>'][$f['op']];
            return "sheets_num($v) $cmp CAST($p AS REAL)";
        case 'empty':
            return "trim($v) = ''";
        case 'before':
        case 'after':
            $bind[$p] = $f['value'];
            return "($v != '' AND $v " . ($f['op'] === 'before' ? '<' : '>') . " $p)";
        case 'between':
            [$bind["{$p}a"], $bind["{$p}b"]] = $f['value'];
            return "($v != '' AND $v BETWEEN {$p}a AND {$p}b)";
        case 'checked':
            return "$v = '1'";
        case 'unchecked':
            return "$v IN ('', '0')";
        default: // any
            $names = [];
            foreach ($f['value'] as $j => $label) {
                $names[] = "{$p}_$j";
                $bind["{$p}_$j"] = $label;
            }
            return "$v IN (" . implode(', ', $names) . ')';
    }
}

/** Sort key over cell expression $v: NULL for empty (sorted last). */
function sheetsSortKeySql(string $type, string $v): string
{
    return match ($type) {
        'number' => "sheets_num($v)",
        'date' => "NULLIF($v, '')",
        'checkbox' => "($v = '1')",
        default => "NULLIF(sheets_fold($v), '')", // text, single_select
    };
}

/**
 * FROM ... WHERE over the rows of $tableId matching $filters (alias r), its bind params, and the ORDER BY for $sort.
 * Shared by sheetsQueryRows and the footer aggregates (formula.php).
 *
 * @return array{from:string, bind:array<string,mixed>, order:string}
 */
function sheetsQuerySql(int $tableId, array $filters, ?array $sort, PDO $db): array
{
    $joins = [];
    $bind = [':t' => $tableId];
    $cell = static function (int $colId) use (&$joins, &$bind): string {
        $a = "c$colId";
        if (!isset($joins[$a])) {
            $joins[$a] = "LEFT JOIN sheet_cells $a ON $a.row_id = r.id AND $a.column_id = :$a";
            $bind[":$a"] = $colId;
        }
        return "COALESCE($a.value_text, '')";
    };
    $where = ['r.table_id = :t'];
    foreach ($filters as $i => $f) {
        $where[] = sheetsFilterSql($f, $cell($f['column']['id']), $i, $bind);
    }
    $order = 'r.sort_order, r.id';
    if ($sort !== null) {
        $key = sheetsSortKeySql($sort['column']['col_type'], $cell($sort['column']['id']));
        $order = "($key IS NULL), $key " . ($sort['desc'] ? 'DESC' : 'ASC') . ", $order";
    }
    if ($filters !== [] || $sort !== null) {
        sheetsQueryRegisterFunctions($db);
    }
    return ['from' => 'FROM sheet_rows r ' . implode(' ', $joins) . ' WHERE ' . implode(' AND ', $where), 'bind' => $bind, 'order' => $order];
}

/**
 * Filter + sort + window one table's rows. $params: limit (1..1000, default 200; PHP_INT_MAX for internal full
 * reads), offset, sort, f (string or list; `filters` accepted as an alias).
 *
 * @return array{rows: list<array<string,mixed>>, total: int, matched: int, limit: int, offset: int,
 *               sort: ?array{column:string,direction:string}, filters: list<array{column:string,op:string,value:mixed}>}
 */
function sheetsQueryRows(int $tableId, array $params = [], ?PDO $db = null): array
{
    $db = $db ?? sheetsGetDb();
    $limit = isset($params['limit']) && is_numeric($params['limit']) ? max(1, (int)$params['limit']) : SHEETS_QUERY_DEFAULT_LIMIT;
    if ($limit !== PHP_INT_MAX) {
        $limit = min(SHEETS_QUERY_MAX_LIMIT, $limit);
    }
    $offset = isset($params['offset']) && is_numeric($params['offset']) ? max(0, (int)$params['offset']) : 0;
    $columns = sheetsListColumns($tableId, $db);
    $sort = sheetsParseSort($params['sort'] ?? null, $columns);
    $filters = sheetsParseFilters($params['f'] ?? $params['filters'] ?? null, $columns);

    $q = sheetsQuerySql($tableId, $filters, $sort, $db);
    $from = $q['from'];
    $bind = $q['bind'];
    $order = $q['order'];

    $count = static function (string $sql, array $params) use ($db): int {
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        return (int)$stmt->fetchColumn();
    };
    $total = $count('SELECT COUNT(*) FROM sheet_rows WHERE table_id = :t', [':t' => $tableId]);
    $matched = $filters === [] ? $total : $count('SELECT COUNT(*) ' . $from, $bind);

    $stmt = $db->prepare("SELECT r.* $from ORDER BY $order LIMIT $limit OFFSET $offset");
    $stmt->execute($bind);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $cells = sheetsLoadRowCells(array_map(static fn(array $r): int => (int)$r['id'], $rows), $db);
    return [
        'rows' => array_map(static fn(array $r): array => sheetsShapeRow($r, $cells[(int)$r['id']]), $rows),
        'total' => $total,
        'matched' => $matched,
        'limit' => $limit,
        'offset' => $offset,
        'sort' => $sort === null ? null : ['column' => $sort['column']['slug'], 'direction' => $sort['desc'] ? 'desc' : 'asc'],
        'filters' => array_map(static fn(array $f): array => ['column' => $f['column']['slug'], 'op' => $f['op'], 'value' => $f['value']], $filters),
    ];
}
