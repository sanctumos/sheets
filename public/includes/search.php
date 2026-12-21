<?php
// Sanctum Sheets - FTS5 search over live workbooks and rows (VISUAL-SPEC §15). Read-only.
//
// Two groups: `workbooks` (title hits on the per-workbook sheets_fts entry) and `rows` (hits in a row's cell_text
// only, so a workbook-title word does not match every row). Trashed workbooks are never returned. The MATCH
// expression is built by sheetsSanitizeFtsQuery(): quoted terms/phrases, punctuation and FTS operators inert, a
// trailing * on a word means prefix search. Checkbox cells are not indexed (see SHEETS_FTS_ROW_SQL).
// Snippets are HTML-escaped with <mark> highlights; row snippets name the matching column: "{Column}: …".

require_once __DIR__ . '/tables.php';

const SHEETS_SEARCH_MARK_OPEN = "\u{E000}";
const SHEETS_SEARCH_MARK_CLOSE = "\u{E001}";
const SHEETS_SEARCH_DEFAULT_LIMIT = 20;
const SHEETS_SEARCH_MAX_LIMIT = 100;
const SHEETS_SEARCH_MAX_TERMS = 32;
const SHEETS_SEARCH_MAX_QUERY = 500;
const SHEETS_SEARCH_SNIPPET_BEFORE = 40;
const SHEETS_SEARCH_SNIPPET_CHARS = 120;

/**
 * Arbitrary text => safe FTS5 MATCH expression (implicit AND of quoted terms/phrases). '' when nothing searchable.
 */
function sheetsSanitizeFtsQuery(string $text): string
{
    $parts = [];
    preg_match_all('/"([^"]*)"|(\S+)/u', $text, $m, PREG_SET_ORDER);
    foreach ($m as $t) {
        $isPhrase = !isset($t[2]);
        $raw = $isPhrase ? $t[1] : $t[2];
        $prefix = !$isPhrase && str_ends_with($raw, '*');
        $clean = trim((string)preg_replace('/[^\p{L}\p{N}_]+/u', ' ', $raw));
        if ($clean === '') {
            continue;
        }
        $parts[] = '"' . $clean . '"' . ($prefix ? '*' : '');
        if (count($parts) >= SHEETS_SEARCH_MAX_TERMS) {
            break;
        }
    }
    return implode(' ', $parts);
}

/** Escape HTML, then turn the private-use mark sentinels into <mark>. */
function sheetsRenderMarked(string $s): string
{
    $s = htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    return str_replace([SHEETS_SEARCH_MARK_OPEN, SHEETS_SEARCH_MARK_CLOSE], ['<mark>', '</mark>'], $s);
}

/** Highlighted words from an FTS highlight() string. @return list<string> */
function sheetsMarkedTokens(string $highlighted): array
{
    $q = preg_quote(SHEETS_SEARCH_MARK_OPEN, '/') . '(.*?)' . preg_quote(SHEETS_SEARCH_MARK_CLOSE, '/');
    preg_match_all('/' . $q . '/u', $highlighted, $m);
    $tokens = [];
    foreach ($m[1] as $span) {
        foreach (preg_split('/[^\p{L}\p{N}_]+/u', $span) ?: [] as $w) {
            if ($w !== '') {
                $tokens[mb_strtolower($w, 'UTF-8')] ??= $w;
            }
        }
    }
    return array_values($tokens);
}

/** Whole-word, case-insensitive regex for any of $tokens (null when there are none). @param list<string> $tokens */
function sheetsTokenRegex(array $tokens): ?string
{
    if ($tokens === []) {
        return null;
    }
    $alt = implode('|', array_map(static fn(string $t): string => preg_quote($t, '/'), $tokens));
    return '/(?<![\p{L}\p{N}_])(?:' . $alt . ')(?![\p{L}\p{N}_])/iu';
}

/**
 * One-line HTML snippet of $text around the first of $tokens (whole words, case-insensitive), each marked.
 *
 * @param list<string> $tokens
 */
function sheetsCellSnippet(string $text, array $tokens): string
{
    $text = trim((string)preg_replace('/\s+/u', ' ', $text));
    $re = sheetsTokenRegex($tokens);
    $start = 0;
    if ($re !== null && preg_match($re, $text, $m, PREG_OFFSET_CAPTURE) === 1) {
        $start = max(0, mb_strlen(substr($text, 0, $m[0][1]), 'UTF-8') - SHEETS_SEARCH_SNIPPET_BEFORE);
    }
    $piece = mb_substr($text, $start, SHEETS_SEARCH_SNIPPET_CHARS, 'UTF-8');
    $cutEnd = $start + mb_strlen($piece, 'UTF-8') < mb_strlen($text, 'UTF-8');
    if ($re !== null) {
        $piece = (string)preg_replace($re, SHEETS_SEARCH_MARK_OPEN . '$0' . SHEETS_SEARCH_MARK_CLOSE, $piece);
    }
    return ($start > 0 ? '…' : '') . sheetsRenderMarked($piece) . ($cutEnd ? '…' : '');
}

/**
 * Search live workbooks (title) and rows (cell text).
 *
 * $opts: workbook_id (scope to one live workbook; 404 workbook.not_found when trashed or missing),
 * limit (1..100, default 20, applied to each group), offset.
 *
 * @return array{query:string, workbook_id:?int, limit:int, offset:int, workbooks:list<array<string,mixed>>,
 *               rows:list<array<string,mixed>>, total_workbooks:int, total_rows:int}
 */
function sheetsSearch(string $q, array $opts = [], ?PDO $db = null): array
{
    $db = $db ?? sheetsGetDb();
    $q = trim($q);
    if ($q === '') {
        throw new SheetsValidationException('q is required.', 'validation.missing_query');
    }
    if (mb_strlen($q, 'UTF-8') > SHEETS_SEARCH_MAX_QUERY) {
        throw new SheetsValidationException('q is limited to ' . SHEETS_SEARCH_MAX_QUERY . ' characters.', 'validation.invalid_query');
    }
    $workbookId = null;
    if (isset($opts['workbook_id']) && $opts['workbook_id'] !== '') {
        $workbookId = sheetsApiId(['workbook_id' => $opts['workbook_id']], 'workbook_id');
        sheetsRequireWorkbook($workbookId, false, $db);
    }
    $limit = isset($opts['limit']) && is_numeric($opts['limit']) ? max(1, min(SHEETS_SEARCH_MAX_LIMIT, (int)$opts['limit'])) : SHEETS_SEARCH_DEFAULT_LIMIT;
    $offset = isset($opts['offset']) && is_numeric($opts['offset']) ? max(0, (int)$opts['offset']) : 0;
    $out = ['query' => $q, 'workbook_id' => $workbookId, 'limit' => $limit, 'offset' => $offset,
        'workbooks' => [], 'rows' => [], 'total_workbooks' => 0, 'total_rows' => 0];
    $match = sheetsSanitizeFtsQuery($q);
    if ($match === '') {
        return $out;
    }
    $scope = $workbookId === null ? '' : ' AND w.id = :w';
    $params = $workbookId === null ? [] : [':w' => $workbookId];
    $marks = "'" . SHEETS_SEARCH_MARK_OPEN . "', '" . SHEETS_SEARCH_MARK_CLOSE . "'";
    $run = static function (string $sql, array $p) use ($db): PDOStatement {
        $stmt = $db->prepare($sql);
        $stmt->execute($p);
        return $stmt;
    };

    // Workbooks: the title-only entry (table_id and row_id NULL).
    $wFrom = 'FROM sheets_fts JOIN workbooks w ON w.id = sheets_fts.workbook_id
        WHERE sheets_fts MATCH :m AND sheets_fts.table_id IS NULL AND sheets_fts.row_id IS NULL AND w.trashed_at IS NULL' . $scope;
    $wp = $params + [':m' => 'workbook_title : (' . $match . ')'];
    $out['total_workbooks'] = (int)$run("SELECT COUNT(*) $wFrom", $wp)->fetchColumn();
    $stmt = $run("SELECT w.id, w.slug, w.title, w.updated_at, highlight(sheets_fts, 3, $marks) AS hl,
            (SELECT COUNT(*) FROM sheet_tables t WHERE t.workbook_id = w.id) AS table_count
        $wFrom ORDER BY bm25(sheets_fts), w.updated_at DESC, w.id DESC LIMIT $limit OFFSET $offset", $wp);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out['workbooks'][] = [
            'workbook_id' => (int)$r['id'],
            'slug' => (string)$r['slug'],
            'title' => (string)$r['title'],
            'title_html' => sheetsRenderMarked((string)$r['hl']),
            'table_count' => (int)$r['table_count'],
            'updated_at' => (string)$r['updated_at'],
        ];
    }

    // Rows: hits in cell_text only.
    $rFrom = 'FROM sheets_fts JOIN sheet_rows r ON r.id = sheets_fts.row_id JOIN sheet_tables t ON t.id = r.table_id
        JOIN workbooks w ON w.id = t.workbook_id
        WHERE sheets_fts MATCH :m AND sheets_fts.row_id IS NOT NULL AND w.trashed_at IS NULL' . $scope;
    $rp = $params + [':m' => 'cell_text : (' . $match . ')'];
    $out['total_rows'] = (int)$run("SELECT COUNT(*) $rFrom", $rp)->fetchColumn();
    $hits = $run("SELECT r.id AS row_id, t.id AS table_id, t.name AS table_name, w.id AS workbook_id, w.title AS workbook_title,
            highlight(sheets_fts, 5, $marks) AS hl
        $rFrom ORDER BY bm25(sheets_fts), w.id, t.sort_order, r.sort_order, r.id LIMIT $limit OFFSET $offset", $rp)->fetchAll(PDO::FETCH_ASSOC);
    $cells = sheetsLoadRowCells(array_map(static fn(array $h): int => (int)$h['row_id'], $hits), $db);
    $columnsByTable = [];
    foreach ($hits as $h) {
        $tableId = (int)$h['table_id'];
        $columns = $columnsByTable[$tableId] ??= sheetsListColumns($tableId, $db);
        $rowCells = $cells[(int)$h['row_id']];
        $out['rows'][] = sheetsShapeRowHit($h, $columns, $rowCells, sheetsMarkedTokens((string)$h['hl']));
    }
    return $out;
}

/**
 * @param list<array<string,mixed>> $columns table columns in order
 * @param array<int,string> $cells column_id => value
 * @param list<string> $tokens highlighted words
 */
function sheetsShapeRowHit(array $h, array $columns, array $cells, array $tokens): array
{
    $hitCol = null;
    $re = sheetsTokenRegex($tokens);
    foreach ($columns as $c) {
        $v = $cells[$c['id']] ?? '';
        if ($c['col_type'] !== 'checkbox' && $v !== '' && $re !== null && preg_match($re, $v) === 1) {
            $hitCol = $c;
            break;
        }
    }
    $first = $columns === [] ? '' : ($cells[$columns[0]['id']] ?? '');
    return [
        'workbook_id' => (int)$h['workbook_id'],
        'workbook_title' => (string)$h['workbook_title'],
        'table_id' => (int)$h['table_id'],
        'table_name' => (string)$h['table_name'],
        'row_id' => (int)$h['row_id'],
        'first_column_value' => $first,
        'column' => $hitCol === null ? null : ['id' => $hitCol['id'], 'slug' => $hitCol['slug'], 'name' => $hitCol['name']],
        // Index lagging the cells (should not happen) falls back to the indexed text without a column label.
        'snippet' => $hitCol === null
            ? sheetsCellSnippet(str_replace([SHEETS_SEARCH_MARK_OPEN, SHEETS_SEARCH_MARK_CLOSE], '', (string)$h['hl']), $tokens)
            : htmlspecialchars($hitCol['name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . ': ' . sheetsCellSnippet($cells[$hitCol['id']], $tokens),
        'snippet_format' => 'html',
    ];
}
