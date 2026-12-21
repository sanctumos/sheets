<?php
// Sanctum Sheets - CSV / TSV import and export (VISUAL-SPEC §7, L14, L22, L26). No XLSX/ODS, no "Replace this table".
//
// Read:   encoding (UTF-8 BOM -> utf-8-bom; valid UTF-8 -> utf-8; else Windows-1252, flagged), delimiter (, ; tab;
//         counted on the first line outside quotes), RFC 4180 records (CRLF / LF / CR; "" escapes; an unclosed quote
//         is 400 csv.unclosed_quote with the line it opened on). Blank lines are ignored. Empty -> 400 csv.empty.
//         More than 10,000 data rows -> 413 csv.too_many_rows for the WHOLE file (never a prefix).
// Detect: per column over every value: checkbox (true/false/yes/no/x/✓/1/0) · number (plain or 1,234.5 grouped) ·
//         date (ISO, or d/m/yyyy-style when at least one reading is valid) · text with <= 20 distinct non-empty values
//         -> single_select (options in order of first appearance, slots 1..6 cycling) · else text. A column holding
//         any value that starts with "=" is text; such values are stored verbatim, never as formulas.
// Dates:  a column whose slash dates read validly both ways and contain a value where the two readings differ
//         (03/04/2026) makes the FILE ambiguous: preview reports ambiguous_dates, import is 400
//         csv.date_order_required until date_order = mdy | dmy. Columns whose data only fits one order use that order.
// Import: workbook (new workbook: v1 "Created" (empty), v2 "Imported {file}" = the imported state) · table (new
//         table; "Before import of {file}" is cut first, then the structural write) · append (headers -> existing
//         columns by name, case-insensitive; existing types kept; unmatched headers and formula columns skipped; never
//         creates columns or options; "Before import of {file}" first). Values that don't fit the column are left
//         blank and counted. Everything runs in one transaction: a failed import leaves nothing behind.
// Export: UTF-8 BOM, comma, CRLF, RFC 4180, header of column names, raw numbers, ISO dates, TRUE/FALSE, select
//         labels; the injection guard prefixes ' to Text/Select values and column names starting = + - @ Tab CR.

require_once __DIR__ . '/domain.php';
require_once __DIR__ . '/workbooks.php';
require_once __DIR__ . '/tables.php';
require_once __DIR__ . '/query.php';
require_once __DIR__ . '/formula.php';
require_once __DIR__ . '/agent_policies.php';

const SHEETS_CSV_MAX_ROWS = 10000;
const SHEETS_CSV_PREVIEW_ROWS = 20;
const SHEETS_CSV_MAX_BYTES = 32 * 1024 * 1024;
const SHEETS_CSV_SELECT_MAX_DISTINCT = 20;
const SHEETS_CSV_ENCODINGS = ['utf-8', 'utf-8-bom', 'windows-1252'];
const SHEETS_CSV_MODES = ['workbook', 'table', 'append'];
const SHEETS_CSV_DATE_ORDERS = ['mdy', 'dmy'];
const SHEETS_CSV_CHECKBOX = ['true' => '1', 'yes' => '1', 'x' => '1', '✓' => '1', '1' => '1', 'false' => '0', 'no' => '0', '0' => '0'];
const SHEETS_CSV_WINDOWS_1252_NOTE = 'Read as Windows-1252';
const SHEETS_CSV_GUARD_CHARS = ['=', '+', '-', '@', "\t", "\r"];

// ---------------------------------------------------------------- input

/** 'csv' string or 'csv_base64' (binary-safe, e.g. Windows-1252 bytes in a JSON body). 400 when missing. */
function sheetsCsvRawInput(array $in): string
{
    if (isset($in['csv_base64']) && is_string($in['csv_base64']) && $in['csv_base64'] !== '') {
        $raw = base64_decode($in['csv_base64'], true);
        if ($raw === false) {
            throw new SheetsValidationException('csv_base64 is not valid base64.', 'validation.invalid_csv');
        }
    } elseif (isset($in['csv']) && is_string($in['csv'])) {
        $raw = $in['csv'];
    } else {
        throw new SheetsValidationException('csv is required (the file contents as a string).', 'validation.missing_csv');
    }
    if (strlen($raw) > SHEETS_CSV_MAX_BYTES) {
        throw new SheetsValidationException('This file is too large to import.', 'csv.too_large', ['bytes' => strlen($raw), 'max_bytes' => SHEETS_CSV_MAX_BYTES], 413);
    }
    return $raw;
}

/** Plain file name (no path, no control characters, max 200 chars); 'import.csv' when absent. */
function sheetsCsvFilename(mixed $v): string
{
    $name = is_string($v) ? trim((string)preg_replace('/[\x00-\x1F\x7F]+/u', '', basename(str_replace('\\', '/', $v)))) : '';
    $name = mb_substr($name, 0, 200);
    return $name === '' ? 'import.csv' : $name;
}

/** Request input for the CSV APIs: JSON body (csv / csv_base64), or multipart/form-data with a `file` upload. */
function sheetsCsvRequestInput(): array
{
    $in = sheetsRequestInput();
    $file = $_FILES['file'] ?? null;
    if (is_array($file) && isset($file['tmp_name'], $file['error'])) {
        if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file((string)$file['tmp_name'])) {
            throw new SheetsValidationException('The file upload failed.', 'csv.upload_failed');
        }
        $in['csv'] = (string)file_get_contents((string)$file['tmp_name']);
        $in['filename'] = $in['filename'] ?? (string)($file['name'] ?? '');
    }
    if (isset($in['columns']) && is_string($in['columns'])) {
        $in['columns'] = json_decode($in['columns'], true);
    }
    return $in;
}

/**
 * Decode raw bytes to UTF-8 text. $encoding null = detect.
 *
 * @return array{text:string, encoding:string}
 */
function sheetsCsvDecode(string $raw, mixed $encoding = null): array
{
    $bom = str_starts_with($raw, "\xEF\xBB\xBF");
    if ($encoding === null || $encoding === '') {
        $encoding = $bom ? 'utf-8-bom' : (mb_check_encoding($raw, 'UTF-8') ? 'utf-8' : 'windows-1252');
    }
    $encoding = is_string($encoding) ? strtolower(trim($encoding)) : '';
    if (!in_array($encoding, SHEETS_CSV_ENCODINGS, true)) {
        throw new SheetsValidationException('encoding must be one of: ' . implode(', ', SHEETS_CSV_ENCODINGS) . '.', 'validation.invalid_encoding');
    }
    if ($encoding === 'windows-1252') {
        return ['text' => (string)mb_convert_encoding($raw, 'UTF-8', 'Windows-1252'), 'encoding' => $encoding];
    }
    $text = $bom ? substr($raw, 3) : $raw;
    if (!mb_check_encoding($text, 'UTF-8')) {
        throw new SheetsValidationException("This file isn't valid UTF-8. Read it as Windows-1252 instead.", 'csv.invalid_encoding');
    }
    return ['text' => $text, 'encoding' => $encoding];
}

/** Delimiter from input (',' ';' 'tab' or a literal tab); 400 otherwise. Null when absent (detect). */
function sheetsCsvDelimiterInput(mixed $v): ?string
{
    if ($v === null || $v === '') {
        return null;
    }
    $map = [',' => ',', 'comma' => ',', ';' => ';', 'semicolon' => ';', "\t" => "\t", 'tab' => "\t", '\t' => "\t"];
    $key = is_string($v) ? ($v === "\t" ? $v : strtolower(trim($v))) : '';
    return $map[$key] ?? throw new SheetsValidationException('delimiter must be one of: ",", ";", "tab".', 'validation.invalid_delimiter');
}

function sheetsCsvDelimiterName(string $d): string
{
    return $d === "\t" ? 'tab' : $d;
}

/** Count , ; and tab on the first line (outside quotes); the most frequent wins, ties in that order, default ','. */
function sheetsCsvDetectDelimiter(string $text): string
{
    $counts = [',' => 0, ';' => 0, "\t" => 0];
    $inQuote = false;
    $len = strlen($text);
    for ($i = 0; $i < $len; $i++) {
        $c = $text[$i];
        if ($c === '"') {
            $inQuote = !$inQuote;
        } elseif (!$inQuote && ($c === "\n" || $c === "\r")) {
            break;
        } elseif (!$inQuote && isset($counts[$c])) {
            $counts[$c]++;
        }
    }
    $best = ',';
    foreach ($counts as $d => $n) {
        if ($n > $counts[$best]) {
            $best = $d;
        }
    }
    return $best;
}

/**
 * RFC 4180 records. Line endings (CRLF, CR, LF) are normalised to LF first, including inside quoted values.
 * Lenient about stray quotes inside unquoted fields and text after a closing quote; strict about an unclosed quote.
 * Records whose cells are all '' (blank lines) are dropped.
 *
 * @return list<array{line:int, cells:list<string>}>
 */
function sheetsCsvParse(string $text, string $delim): array
{
    $s = str_replace(["\r\n", "\r"], "\n", $text);
    $len = strlen($s);
    $stop = $delim . "\n";
    $records = [];
    $row = [];
    $line = 1;
    $rowLine = 1;
    $i = 0;
    $push = static function (array $row, int $at) use (&$records): void {
        foreach ($row as $cell) {
            if ($cell !== '') {
                $records[] = ['line' => $at, 'cells' => $row];
                return;
            }
        }
    };
    while ($i < $len) {
        if ($s[$i] === '"') {
            $opened = $line;
            $i++;
            $field = '';
            while (true) {
                $j = strpos($s, '"', $i);
                if ($j === false) {
                    throw new SheetsValidationException("Line $opened has an unclosed quote.", 'csv.unclosed_quote', ['line' => $opened]);
                }
                $chunk = substr($s, $i, $j - $i);
                $field .= $chunk;
                $line += substr_count($chunk, "\n");
                if ($j + 1 < $len && $s[$j + 1] === '"') {
                    $field .= '"';
                    $i = $j + 2;
                    continue;
                }
                $i = $j + 1;
                break;
            }
            $k = strcspn($s, $stop, $i);
            $field .= substr($s, $i, $k);
            $i += $k;
        } else {
            $k = strcspn($s, $stop, $i);
            $field = substr($s, $i, $k);
            $i += $k;
        }
        $row[] = $field;
        if ($i >= $len) {
            break;
        }
        if ($s[$i] === $delim) {
            $i++;
            if ($i >= $len) {
                $row[] = '';
            }
            continue;
        }
        $push($row, $rowLine); // newline
        $row = [];
        $i++;
        $line++;
        $rowLine = $line;
    }
    if ($row !== []) {
        $push($row, $rowLine);
    }
    return $records;
}

/**
 * Decode + split + shape a CSV per the request fields (csv|csv_base64, filename, delimiter, encoding,
 * first_row_is_column_names). Never writes.
 *
 * @return array{filename:string, encoding:string, delimiter:string, first_row_is_column_names:bool,
 *               headers:list<string>, rows:list<list<string>>, width:int}
 */
function sheetsCsvRead(array $in): array
{
    $raw = sheetsCsvRawInput($in);
    $delim = sheetsCsvDelimiterInput($in['delimiter'] ?? null);
    $decoded = sheetsCsvDecode($raw, $in['encoding'] ?? null);
    $delim ??= sheetsCsvDetectDelimiter($decoded['text']);
    $records = sheetsCsvParse($decoded['text'], $delim);
    $hasHeader = !array_key_exists('first_row_is_column_names', $in) || $in['first_row_is_column_names'] === null
        || $in['first_row_is_column_names'] === '' || sheetsInputBool($in['first_row_is_column_names']);
    $header = $hasHeader && $records !== [] ? array_shift($records)['cells'] : [];
    if ($records === []) {
        throw new SheetsValidationException('This file has no rows.', 'csv.empty');
    }
    $count = count($records);
    if ($count > SHEETS_CSV_MAX_ROWS) {
        throw new SheetsValidationException(
            'This file has ' . number_format($count) . ' rows. Sheets imports up to ' . number_format(SHEETS_CSV_MAX_ROWS) . ' rows at a time.',
            'csv.too_many_rows',
            ['row_count' => $count, 'max_rows' => SHEETS_CSV_MAX_ROWS],
            413
        );
    }
    $width = count($header);
    foreach ($records as $r) {
        $width = max($width, count($r['cells']));
    }
    $headers = [];
    for ($c = 0; $c < $width; $c++) {
        $name = mb_substr(trim((string)($header[$c] ?? '')), 0, SHEETS_MAX_NAME_LENGTH);
        $headers[] = $name === '' ? 'Column ' . ($c + 1) : $name;
    }
    $rows = array_map(static fn(array $r): array => array_pad($r['cells'], $width, ''), $records);
    return [
        'filename' => sheetsCsvFilename($in['filename'] ?? null),
        'encoding' => $decoded['encoding'],
        'delimiter' => $delim,
        'first_row_is_column_names' => $hasHeader,
        'headers' => $headers,
        'rows' => $rows,
        'width' => $width,
    ];
}

// ---------------------------------------------------------------- value readers

/** Plain (-12, 3.5) or grouped (1,234.5) number -> stored text without grouping; null otherwise. */
function sheetsCsvNumber(string $v): ?string
{
    $v = trim($v);
    if (sheetsQueryIsNumber($v)) {
        return $v;
    }
    if (preg_match('/^[+-]?\d{1,3}(?:,\d{3})+(?:\.\d+)?$/', $v) === 1) {
        $plain = str_replace(',', '', $v);
        return strlen($plain) <= 64 ? $plain : null;
    }
    return null;
}

/** true/false/yes/no/x/✓/1/0 (case-insensitive) -> '1' / '0'; null otherwise. */
function sheetsCsvCheckbox(string $v): ?string
{
    return SHEETS_CSV_CHECKBOX[mb_strtolower(trim($v), 'UTF-8')] ?? null;
}

/**
 * Both readings of a d/m/yyyy-style date (separators / . -), each ISO or null when invalid; null when the value
 * does not have that shape.
 *
 * @return array{mdy:?string, dmy:?string}|null
 */
function sheetsCsvSlashDate(string $v): ?array
{
    if (preg_match('~^(\d{1,2})([/.-])(\d{1,2})\2(\d{4})$~', trim($v), $m) !== 1) {
        return null;
    }
    $a = (int)$m[1];
    $b = (int)$m[3];
    $y = (int)$m[4];
    $iso = static fn(int $mo, int $d): ?string => checkdate($mo, $d, $y) ? sprintf('%04d-%02d-%02d', $y, $mo, $d) : null;
    return ['mdy' => $iso($a, $b), 'dmy' => $iso($b, $a)];
}

/**
 * How one date column reads its slash dates: a forced order when only one fits all of them, ambiguous when both fit
 * and some value reads differently, else null (each value's single valid reading).
 *
 * @param list<string> $values
 * @return array{order:?string, ambiguous:bool}
 */
function sheetsCsvDatePlan(array $values): array
{
    $mdyOk = true;
    $dmyOk = true;
    $ambig = false;
    $any = false;
    foreach ($values as $v) {
        $r = sheetsCsvSlashDate($v);
        if ($r === null) {
            continue;
        }
        $any = true;
        $mdyOk = $mdyOk && $r['mdy'] !== null;
        $dmyOk = $dmyOk && $r['dmy'] !== null;
        $ambig = $ambig || ($r['mdy'] !== null && $r['dmy'] !== null && $r['mdy'] !== $r['dmy']);
    }
    if (!$any) {
        return ['order' => null, 'ambiguous' => false];
    }
    if ($mdyOk !== $dmyOk) {
        return ['order' => $mdyOk ? 'mdy' : 'dmy', 'ambiguous' => false];
    }
    return ['order' => null, 'ambiguous' => $ambig];
}

/** ISO date for $v under the column's date plan and the file's date order; null when it is not a date. */
function sheetsCsvDate(string $v, array $plan, ?string $dateOrder): ?string
{
    $v = trim($v);
    if (sheetsQueryIsDate($v)) {
        return $v;
    }
    $r = sheetsCsvSlashDate($v);
    if ($r === null) {
        return null;
    }
    $order = $plan['order'] ?? ($plan['ambiguous'] ? $dateOrder : null);
    if ($order !== null) {
        return $r[$order];
    }
    return $r['mdy'] === $r['dmy'] || $r['dmy'] === null ? $r['mdy'] : ($r['mdy'] === null ? $r['dmy'] : null);
}

/**
 * Stored text for one CSV value in $column (shipped shape: id, slug, name, col_type, options), with the column's
 * date plan. Returns null when the value does not fit (it will be left blank and counted). '' stays ''.
 * The candidate is finally checked by the shipped sheetsNormalizeCellValue() so the type rules live in one place.
 */
function sheetsCsvConvert(array $column, string $v, array $datePlan = ['order' => null, 'ambiguous' => false], ?string $dateOrder = null): ?string
{
    if (trim($v) === '') {
        return '';
    }
    $candidate = match ($column['col_type']) {
        'number' => sheetsCsvNumber($v),
        'date' => sheetsCsvDate($v, $datePlan, $dateOrder),
        'checkbox' => sheetsCsvCheckbox($v),
        'single_select' => trim($v),
        default => $v,
    };
    if ($candidate === null) {
        return null;
    }
    try {
        return sheetsNormalizeCellValue($column, $candidate);
    } catch (SheetsValidationException) {
        return null;
    }
}

// ---------------------------------------------------------------- detection

/**
 * Options for a select column: distinct trimmed non-empty values in order of first appearance (labels <= 100
 * characters), slots 1..6 cycling, capped at SHEETS_MAX_SELECT_OPTIONS.
 *
 * @param list<string> $values
 * @return list<array{label:string,slot:int}>
 */
function sheetsCsvSelectOptions(array $values): array
{
    $out = [];
    $seen = [];
    foreach ($values as $v) {
        $label = trim($v);
        if ($label === '' || isset($seen[$label]) || mb_strlen($label) > SHEETS_MAX_OPTION_LABEL) {
            continue;
        }
        if (count($out) >= SHEETS_MAX_SELECT_OPTIONS) {
            break;
        }
        $seen[$label] = true;
        $out[] = ['label' => $label, 'slot' => count($out) % 6 + 1];
    }
    return $out;
}

/**
 * Detected type of one column (every value considered) plus select options when detected as single_select.
 *
 * @param list<string> $values
 * @return array{type:string, options:list<array{label:string,slot:int}>, empty:bool}
 */
function sheetsCsvDetectColumn(array $values): array
{
    $vals = [];
    foreach ($values as $v) {
        $t = trim($v);
        if ($t !== '') {
            $vals[] = $t;
        }
    }
    $text = ['type' => 'text', 'options' => [], 'empty' => $vals === []];
    if ($vals === []) {
        return $text;
    }
    foreach ($vals as $v) {
        if (str_starts_with($v, '=')) {
            return $text; // "=..." is text, never a formula, and never forces a select/number reading
        }
    }
    $all = static function (callable $test) use ($vals): bool {
        foreach ($vals as $v) {
            if (!$test($v)) {
                return false;
            }
        }
        return true;
    };
    if ($all(static fn(string $v): bool => sheetsCsvCheckbox($v) !== null)) {
        return ['type' => 'checkbox', 'options' => [], 'empty' => false];
    }
    if ($all(static fn(string $v): bool => sheetsCsvNumber($v) !== null)) {
        return ['type' => 'number', 'options' => [], 'empty' => false];
    }
    if ($all(static function (string $v): bool {
        if (sheetsQueryIsDate($v)) {
            return true;
        }
        $r = sheetsCsvSlashDate($v);
        return $r !== null && ($r['mdy'] !== null || $r['dmy'] !== null);
    })) {
        return ['type' => 'date', 'options' => [], 'empty' => false];
    }
    $distinct = array_values(array_unique($vals));
    if (count($distinct) <= SHEETS_CSV_SELECT_MAX_DISTINCT) {
        $options = sheetsCsvSelectOptions($distinct);
        if (count($options) === count($distinct)) {
            return ['type' => 'single_select', 'options' => $options, 'empty' => false];
        }
    }
    return $text;
}

// ---------------------------------------------------------------- mapping plan

function sheetsCsvMode(mixed $v, string $default = 'workbook'): string
{
    $mode = ($v === null || $v === '') ? $default : (is_string($v) ? strtolower(trim($v)) : '');
    if (!in_array($mode, SHEETS_CSV_MODES, true)) {
        throw new SheetsValidationException('mode must be one of: ' . implode(', ', SHEETS_CSV_MODES) . '.', 'validation.invalid_mode');
    }
    return $mode;
}

function sheetsCsvDateOrder(mixed $v): ?string
{
    if ($v === null || $v === '') {
        return null;
    }
    $o = is_string($v) ? strtolower(trim($v)) : '';
    if (!in_array($o, SHEETS_CSV_DATE_ORDERS, true)) {
        throw new SheetsValidationException('date_order must be mdy or dmy.', 'validation.invalid_date_order');
    }
    return $o;
}

/**
 * Caller overrides: columns = [{index, name?, type?, skip?}] (index is 0-based). Returns index => override.
 *
 * @return array<int,array{name?:string,type?:string,skip?:bool}>
 */
function sheetsCsvColumnOverrides(mixed $columns, int $width): array
{
    if ($columns === null || $columns === '' || $columns === []) {
        return [];
    }
    $bad = static fn(string $why): SheetsValidationException => new SheetsValidationException("Invalid columns: $why", 'validation.invalid_columns');
    if (!is_array($columns) || !array_is_list($columns)) {
        throw $bad('expected a list of {index, name, type, skip}.');
    }
    $out = [];
    foreach ($columns as $c) {
        $idx = is_array($c) ? ($c['index'] ?? null) : null;
        if (!is_int($idx) || $idx < 0 || $idx >= $width) {
            throw $bad('each entry needs an index from 0 to ' . ($width - 1) . '.');
        }
        $o = [];
        if (isset($c['name']) && $c['name'] !== '') {
            $o['name'] = sheetsCleanName($c['name']);
        }
        if (isset($c['type']) && $c['type'] !== '') {
            $o['type'] = sheetsCleanColumnType($c['type']);
        }
        if (array_key_exists('skip', $c)) {
            $o['skip'] = sheetsInputBool($c['skip']);
        }
        $out[$idx] = $o;
    }
    return $out;
}

/** Make a column name unique (case-insensitive) among $used by appending " 2", " 3"... */
function sheetsCsvUniqueName(string $name, array &$used): string
{
    $candidate = $name;
    for ($n = 2; isset($used[mb_strtolower($candidate, 'UTF-8')]); $n++) {
        $suffix = ' ' . $n;
        $candidate = mb_substr($name, 0, SHEETS_MAX_NAME_LENGTH - strlen($suffix)) . $suffix;
    }
    $used[mb_strtolower($candidate, 'UTF-8')] = true;
    return $candidate;
}

/**
 * Column-by-column plan for $mode. $tableColumns = the append target's columns (append only).
 * Each entry: index, header, name, detected_type, type, options, skip, skip_suggested, status
 * (create | matched | skipped | unmatched | formula), column (shipped column shape to write into, or null),
 * date_plan, invalid_count, issue.
 *
 * @return array{columns:list<array<string,mixed>>, ambiguous_dates:bool, invalid_values:int,
 *               skipped_headers:list<string>, formula_headers:list<string>, used:int}
 */
function sheetsCsvPlan(array $parsed, string $mode, mixed $overrides = null, ?array $tableColumns = null, ?string $dateOrder = null): array
{
    $width = $parsed['width'];
    $ov = sheetsCsvColumnOverrides($overrides, $width);
    $byName = [];
    foreach ($tableColumns ?? [] as $tc) {
        $byName[mb_strtolower(trim($tc['name']), 'UTF-8')] ??= $tc;
    }
    $usedNames = [];
    $matchedIds = [];
    $plan = [];
    $ambiguous = false;
    $invalid = 0;
    $skippedHeaders = [];
    $formulaHeaders = [];
    $used = 0;
    for ($c = 0; $c < $width; $c++) {
        $values = array_column($parsed['rows'], $c);
        $det = sheetsCsvDetectColumn($values);
        $o = $ov[$c] ?? [];
        $header = $parsed['headers'][$c];
        $entry = [
            'index' => $c, 'header' => $header, 'name' => $header, 'detected_type' => $det['type'], 'type' => $det['type'],
            'options' => $det['options'], 'skip' => (bool)($o['skip'] ?? false), 'skip_suggested' => $det['empty'],
            'status' => 'create', 'column' => null, 'date_plan' => ['order' => null, 'ambiguous' => false],
            'invalid_count' => 0, 'issue' => null,
        ];
        if ($mode === 'append') {
            $target = $byName[mb_strtolower($header, 'UTF-8')] ?? null;
            if ($target !== null && isset($matchedIds[$target['id']])) {
                $target = null; // a second CSV column with the same name never writes the same column twice
            }
            if ($entry['skip']) {
                $entry['status'] = 'skipped';
            } elseif ($target === null) {
                $entry['status'] = 'unmatched';
                $entry['issue'] = 'skipped — no column "' . $header . '"';
                $skippedHeaders[] = $header;
            } elseif ($target['formula'] !== null) {
                $entry['status'] = 'formula';
                $entry['issue'] = 'computed — skipped';
                $formulaHeaders[] = $header;
            } else {
                $entry['status'] = 'matched';
            }
            if ($target !== null) {
                $entry['name'] = $target['name'];
                $entry['type'] = $target['col_type'];
                $entry['options'] = $target['options'];
                $entry['column_id'] = $target['id'];
                if ($entry['status'] === 'matched') {
                    $entry['column'] = $target;
                    $matchedIds[$target['id']] = true;
                }
            } else {
                $entry['column_id'] = null;
            }
        } else {
            if ($entry['skip']) {
                $entry['status'] = 'skipped';
            }
            if (isset($o['type']) && $o['type'] !== $det['type']) {
                $entry['type'] = $o['type'];
                $entry['options'] = $o['type'] === 'single_select' ? sheetsCsvSelectOptions($values) : [];
                if ($o['type'] === 'single_select' && $entry['options'] === []) {
                    $entry['type'] = 'text'; // nothing to offer as options
                }
            }
            $entry['name'] = $o['name'] ?? $header;
            if (!$entry['skip']) {
                $entry['name'] = sheetsCsvUniqueName($entry['name'], $usedNames);
                $entry['column'] = ['id' => 0, 'slug' => sheetsSlugify($entry['name'], 'column'), 'name' => $entry['name'],
                    'col_type' => $entry['type'], 'options' => $entry['options'], 'formula' => null];
            }
        }
        if ($entry['column'] !== null) {
            $used++;
            if ($entry['type'] === 'date') {
                $entry['date_plan'] = sheetsCsvDatePlan($values);
                $ambiguous = $ambiguous || $entry['date_plan']['ambiguous'];
            }
            $bad = 0;
            foreach ($values as $v) {
                if (sheetsCsvConvert($entry['column'], $v, $entry['date_plan'], $dateOrder ?? 'mdy') === null) {
                    $bad++;
                }
            }
            $entry['invalid_count'] = $bad;
            $invalid += $bad;
            if ($bad > 0) {
                $entry['issue'] = sheetsCsvIssueText($entry['type'], $bad);
            }
        }
        $plan[] = $entry;
    }
    return [
        'columns' => $plan, 'ambiguous_dates' => $ambiguous, 'invalid_values' => $invalid,
        'skipped_headers' => $skippedHeaders, 'formula_headers' => $formulaHeaders, 'used' => $used,
    ];
}

/** Issue line, e.g. "3 values aren't dates — they'll be left blank". */
function sheetsCsvIssueText(string $type, int $n): string
{
    [$one, $many] = [
        'number' => ["isn't a number", "aren't numbers"], 'date' => ["isn't a date", "aren't dates"],
        'checkbox' => ["isn't yes/no", "aren't yes/no"], 'single_select' => ["isn't an option", "aren't options"],
        'text' => ['is too long', 'are too long'],
    ][$type];
    return $n === 1 ? "1 value $one — it'll be left blank" : "$n values $many — they'll be left blank";
}

/** Public column entry (drops the internal column/date_plan). */
function sheetsCsvShapePlanColumn(array $e): array
{
    $out = $e;
    unset($out['column'], $out['date_plan']);
    $out['ambiguous_dates'] = $e['date_plan']['ambiguous'];
    return $out;
}

// ---------------------------------------------------------------- preview

/**
 * Read-only preview: detection, mapping, the first 20 data rows and issue counts. Append needs table_id (the
 * target's columns drive the mapping). 404 / 409 workbook.trashed for an unknown / trashed target.
 */
function sheetsCsvPreview(array $in, ?PDO $db = null): array
{
    $db = $db ?? sheetsGetDb();
    $mode = sheetsCsvMode($in['mode'] ?? null);
    $dateOrder = sheetsCsvDateOrder($in['date_order'] ?? null);
    $tableColumns = null;
    $target = sheetsCsvTarget($in, $mode, $db);
    if ($mode === 'append') {
        $tableColumns = sheetsListColumns($target['table']['id'], $db);
    }
    $parsed = sheetsCsvRead($in);
    $plan = sheetsCsvPlan($parsed, $mode, $in['columns'] ?? null, $tableColumns, $dateOrder);
    return [
        'mode' => $mode,
        'filename' => $parsed['filename'],
        'encoding' => $parsed['encoding'],
        'windows_1252' => $parsed['encoding'] === 'windows-1252',
        'encoding_note' => $parsed['encoding'] === 'windows-1252' ? SHEETS_CSV_WINDOWS_1252_NOTE : null,
        'delimiter' => sheetsCsvDelimiterName($parsed['delimiter']),
        'first_row_is_column_names' => $parsed['first_row_is_column_names'],
        'row_count' => count($parsed['rows']),
        'max_rows' => SHEETS_CSV_MAX_ROWS,
        'headers' => $parsed['headers'],
        'rows' => array_slice($parsed['rows'], 0, SHEETS_CSV_PREVIEW_ROWS),
        'columns' => array_map('sheetsCsvShapePlanColumn', $plan['columns']),
        'ambiguous_dates' => $plan['ambiguous_dates'],
        'date_order' => $dateOrder,
        'issues' => [
            'invalid_values' => $plan['invalid_values'],
            'skipped_headers' => $plan['skipped_headers'],
            'formula_headers' => $plan['formula_headers'],
            'skip_suggested' => array_values(array_map(static fn(array $c): int => $c['index'],
                array_filter($plan['columns'], static fn(array $c): bool => $c['skip_suggested']))),
        ],
        'workbook_id' => $target['workbook']['id'] ?? null,
        'table_id' => $target['table']['id'] ?? null,
        'can_import' => $plan['used'] > 0 && (!$plan['ambiguous_dates'] || $dateOrder !== null),
    ];
}

/**
 * Target workbook / table for a mode: workbook -> none; table -> workbook_id; append -> table_id (and
 * workbook_id, when given, must own the table). 404 unknown, 409 workbook.trashed.
 *
 * @return array{workbook?:array, table?:array}
 */
function sheetsCsvTarget(array $in, string $mode, PDO $db): array
{
    if ($mode === 'workbook') {
        return [];
    }
    if ($mode === 'table') {
        return ['workbook' => sheetsRequireWritableWorkbook(sheetsApiId($in, 'workbook_id'), $db)];
    }
    $tableId = sheetsApiId($in, 'table_id');
    $wbId = sheetsEntityWorkbookId('table', $tableId, true, $db);
    $given = $in['workbook_id'] ?? null;
    if ($given !== null && $given !== '' && (string)$given !== (string)$wbId) {
        throw new SheetsNotFoundException('Table not found.', 'table.not_found');
    }
    return ['workbook' => sheetsRequireWritableWorkbook($wbId, $db), 'table' => sheetsRequireTable($tableId, $db)];
}

// ---------------------------------------------------------------- import

/** Table name: table_name, else the file name without its extension, else $fallback. */
function sheetsCsvTableName(array $in, string $filename, bool $filenameGiven, string $fallback): string
{
    if (isset($in['table_name']) && $in['table_name'] !== '') {
        return sheetsCleanName($in['table_name'], 'table_name');
    }
    $base = $filenameGiven ? trim((string)preg_replace('/\.(csv|tsv|txt)$/i', '', $filename)) : '';
    return $base === '' ? $fallback : mb_substr($base, 0, SHEETS_MAX_NAME_LENGTH);
}

/**
 * Insert a table and its planned columns (inside the caller's structural write). Reuses the shipped option
 * normaliser, slug helpers and option encoding; returns the table id and the live column per plan index.
 *
 * @return array{0:int, 1:array<int,array<string,mixed>>}
 */
function sheetsCsvInsertTable(int $workbookId, string $name, array $plan, PDO $db): array
{
    $now = sheetsUtcNow();
    $slug = sheetsUniqueSlug(sheetsSlugify($name, 'table'), static fn(string $s): bool => sheetsTableSlugTaken($workbookId, $s, null, $db));
    $db->prepare(
        'INSERT INTO sheet_tables (workbook_id, slug, name, sort_order, created_at, updated_at)
         VALUES (:w, :s, :n, (SELECT COALESCE(MAX(sort_order), 0) + 1 FROM sheet_tables WHERE workbook_id = :w), :t, :t)'
    )->execute([':w' => $workbookId, ':s' => $slug, ':n' => $name, ':t' => $now]);
    $tableId = (int)$db->lastInsertId();
    $insert = $db->prepare(
        'INSERT INTO sheet_columns (table_id, slug, name, col_type, options_json, sort_order, formula, created_at, updated_at)
         VALUES (:t, :s, :n, :ty, :o, :so, NULL, :now, :now)'
    );
    $live = [];
    $order = 0;
    foreach ($plan['columns'] as $e) {
        if ($e['column'] === null) {
            continue;
        }
        $options = sheetsNormalizeOptions($e['type'], $e['options']);
        $colSlug = sheetsUniqueSlug(sheetsSlugify($e['name'], 'column'), static fn(string $s): bool => sheetsColumnSlugTaken($tableId, $s, null, $db));
        $insert->execute([
            ':t' => $tableId, ':s' => $colSlug, ':n' => $e['name'], ':ty' => $e['type'],
            ':o' => sheetsEncodeColumnOptions($options, null), ':so' => ++$order, ':now' => $now,
        ]);
        $live[$e['index']] = sheetsRequireColumn((int)$db->lastInsertId(), $db);
    }
    return [$tableId, $live];
}

/**
 * Append every CSV row to $tableId: an empty cell for every table column, the converted value for mapped ones.
 * Formula cells of the new rows are evaluated. Returns [rows imported, values left blank].
 *
 * @param array<int,array<string,mixed>> $live plan index => live column
 * @return array{0:int,1:int}
 */
function sheetsCsvInsertRows(int $tableId, array $parsed, array $plan, array $live, ?string $dateOrder, PDO $db): array
{
    $allCols = array_map(static fn(array $c): int => $c['id'], sheetsListColumns($tableId, $db));
    $datePlans = array_column($plan['columns'], 'date_plan', 'index');
    $max = $db->prepare('SELECT COALESCE(MAX(sort_order), 0) FROM sheet_rows WHERE table_id = :t');
    $max->execute([':t' => $tableId]);
    $sort = (int)$max->fetchColumn();
    $now = sheetsUtcNow();
    $insRow = $db->prepare('INSERT INTO sheet_rows (table_id, sort_order, version, created_at, updated_at) VALUES (:t, :o, 1, :n, :n)');
    $insCell = $db->prepare('INSERT INTO sheet_cells (row_id, column_id, value_text, created_at, updated_at) VALUES (:r, :c, :v, :n, :n)');
    $blank = 0;
    $rowIds = [];
    foreach ($parsed['rows'] as $row) {
        $insRow->execute([':t' => $tableId, ':o' => ++$sort, ':n' => $now]);
        $rowId = (int)$db->lastInsertId();
        $rowIds[] = $rowId;
        $cells = array_fill_keys($allCols, '');
        foreach ($live as $idx => $col) {
            $v = sheetsCsvConvert($col, $row[$idx], $datePlans[$idx], $dateOrder);
            if ($v === null) {
                $blank++;
                $v = '';
            }
            $cells[$col['id']] = $v;
        }
        foreach ($cells as $colId => $v) {
            $insCell->execute([':r' => $rowId, ':c' => $colId, ':v' => $v, ':n' => $now]);
        }
    }
    sheetsFormulaRecompute($tableId, $rowIds, $db);
    return [count($rowIds), $blank];
}

/**
 * Apply an import. $actor is the authenticated user. Agents need full_manage on the workbook (global policy for
 * mode=workbook): 403 policy.write_denied otherwise. Table / append need expected_version (workbook): stale ->
 * 409 workbook.version_conflict with current_version.
 *
 * @return array<string,mixed> workbook, table, columns, mode, imported_rows, blank_values, skipped_headers,
 *                             formula_headers, created_workbook_id, created_table_id, revision_before, revision
 */
function sheetsImportCsv(array $in, array $actor, ?PDO $db = null): array
{
    $db = $db ?? sheetsGetDb();
    $uid = (int)$actor['id'];
    $mode = sheetsCsvMode($in['mode'] ?? null);
    $dateOrder = sheetsCsvDateOrder($in['date_order'] ?? null);
    $target = sheetsCsvTarget($in, $mode, $db);
    sheetsRequireCanonicalWrite($actor, $target['workbook']['id'] ?? null, $db);
    $title = $mode === 'workbook' ? sheetsCleanTitle($in['title'] ?? '') : null;
    $expected = $mode === 'workbook' ? 1 : sheetsExpectedVersion($in);
    $parsed = sheetsCsvRead($in);
    $plan = sheetsCsvPlan($parsed, $mode, $in['columns'] ?? null, $mode === 'append' ? sheetsListColumns($target['table']['id'], $db) : null, $dateOrder);
    if ($plan['used'] === 0) {
        throw new SheetsValidationException(
            $mode === 'append' ? 'No CSV column matches a column of this table.' : 'Every column is skipped; nothing to import.',
            'csv.no_columns'
        );
    }
    if ($plan['ambiguous_dates'] && $dateOrder === null) {
        throw new SheetsValidationException('Dates in this file read both ways. Choose month first (mdy) or day first (dmy).', 'csv.date_order_required');
    }
    $file = $parsed['filename'];
    $filenameGiven = isset($in['filename']) && is_string($in['filename']) && trim($in['filename']) !== '';

    return sheetsTransaction($db, function () use ($db, $uid, $mode, $target, $title, $expected, $parsed, $plan, $dateOrder, $file, $in, $filenameGiven): array {
        $before = null;
        $createdWb = null;
        if ($mode === 'workbook') {
            $createdWb = sheetsCreateWorkbook(['title' => $title], $uid, $db);
            $wbId = $createdWb['id'];
        } else {
            $wbId = $target['workbook']['id'];
            $before = sheetsStructuralWrite($wbId, ['expected_version' => $expected], $uid, $db, "Before import of $file", static fn() => null);
            $expected = $before['workbook']['version'];
        }
        if ($mode === 'append') {
            $tableId = $target['table']['id'];
            $live = [];
            foreach ($plan['columns'] as $e) {
                if ($e['column'] !== null) {
                    $live[$e['index']] = $e['column'];
                }
            }
            sheetsTouchWorkbook($wbId, $uid, $db);
            [$rows, $blank] = sheetsCsvInsertRows($tableId, $parsed, $plan, $live, $dateOrder, $db);
            sheetsFtsSyncWorkbook($wbId, $db);
            $wb = sheetsRequireWorkbook($wbId, false, $db);
            $revision = null;
        } else {
            $fallback = $mode === 'workbook' ? 'Table 1' : 'Table ' . (count(sheetsListTables($wbId, $db)) + 1);
            $name = sheetsCsvTableName($in, $file, $filenameGiven, $fallback);
            $summary = $mode === 'workbook' ? "Imported $file" : "Imported $file as table \"$name\"";
            $out = sheetsStructuralWrite($wbId, ['expected_version' => $expected], $uid, $db, $summary,
                static function () use ($db, $wbId, $name, $plan, $parsed, $dateOrder): array {
                    [$tableId, $live] = sheetsCsvInsertTable($wbId, $name, $plan, $db);
                    return [$tableId, ...sheetsCsvInsertRows($tableId, $parsed, $plan, $live, $dateOrder, $db)];
                });
            [$tableId, $rows, $blank] = $out['result'];
            $wb = $out['workbook'];
            $revision = $out['revision']['version'];
        }
        return [
            'mode' => $mode,
            'workbook' => $wb,
            'table' => sheetsRequireTable($tableId, $db),
            'columns' => sheetsListColumns($tableId, $db),
            'filename' => $file,
            'imported_rows' => $rows,
            'blank_values' => $blank,
            'skipped_headers' => $plan['skipped_headers'],
            'formula_headers' => $plan['formula_headers'],
            'created_workbook_id' => $createdWb['id'] ?? null,
            'created_table_id' => $mode === 'append' ? null : $tableId,
            'revision_before' => $before['revision']['version'] ?? null,
            'revision' => $revision,
        ];
    });
}

// ---------------------------------------------------------------- export

/** CSV-injection guard: prefix ' to a value starting with = + - @ Tab or CR. */
function sheetsCsvGuard(string $v): string
{
    return $v !== '' && in_array($v[0], SHEETS_CSV_GUARD_CHARS, true) ? "'" . $v : $v;
}

/** RFC 4180 field: quoted (with "" escapes) when it holds a comma, quote, CR or LF. */
function sheetsCsvField(string $v): string
{
    return strpbrk($v, ",\"\r\n") === false ? $v : '"' . str_replace('"', '""', $v) . '"';
}

/** One stored cell as export text (§7.4). Formula columns export their stored value; errors are stored as ''. */
function sheetsCsvExportValue(array $column, string $v): string
{
    return match ($column['col_type']) {
        'number' => sheetsQueryIsNumber($v) ? ltrim($v, '+') : sheetsCsvGuard($v),
        'checkbox' => $v === '1' ? 'TRUE' : 'FALSE',
        default => sheetsCsvGuard($v), // text, single_select (label), date (ISO; guarded for safety)
    };
}

/** @return list<string> lower-case slugs from "a,b" or a list */
function sheetsCsvHideList(mixed $hide): array
{
    if ($hide === null || $hide === '' || $hide === []) {
        return [];
    }
    $parts = is_array($hide) ? $hide : explode(',', is_string($hide) ? $hide : '');
    $out = [];
    foreach ($parts as $p) {
        $p = is_string($p) ? strtolower(trim($p)) : '';
        if ($p !== '') {
            $out[] = $p;
        }
    }
    return array_values(array_unique($out));
}

/**
 * Export one table. $params: view (all|shown, default all); for shown: sort, f (list-rows wire format) and hide
 * (comma-separated slugs; hiding the first column is 400 validation.invalid_hide). 404 unknown table, 409 trashed.
 *
 * @return array{filename:string, body:string, row_count:int, column_count:int, view:string}
 */
function sheetsExportCsv(int $tableId, array $params = [], ?PDO $db = null): array
{
    $db = $db ?? sheetsGetDb();
    $wbId = sheetsEntityWorkbookId('table', $tableId, true, $db);
    $wb = sheetsRequireWritableWorkbook($wbId, $db);
    $table = sheetsRequireTable($tableId, $db);
    $view = is_string($params['view'] ?? null) && $params['view'] !== '' ? strtolower($params['view']) : 'all';
    if (!in_array($view, ['all', 'shown'], true)) {
        throw new SheetsValidationException('view must be all or shown.', 'validation.invalid_view');
    }
    $columns = sheetsListColumns($tableId, $db);
    $query = ['limit' => PHP_INT_MAX];
    if ($view === 'shown') {
        $hide = sheetsCsvHideList($params['hide'] ?? null);
        $slugs = array_column($columns, 'slug');
        foreach ($hide as $slug) {
            if (!in_array($slug, $slugs, true)) {
                throw new SheetsValidationException("Invalid hide: unknown column \"$slug\".", 'validation.invalid_hide', ['column' => $slug]);
            }
        }
        if ($columns !== [] && in_array($columns[0]['slug'], $hide, true)) {
            throw new SheetsValidationException("Invalid hide: the first column can't be hidden.", 'validation.invalid_hide', ['column' => $columns[0]['slug']]);
        }
        $columns = array_values(array_filter($columns, static fn(array $c): bool => !in_array($c['slug'], $hide, true)));
        $query += ['sort' => $params['sort'] ?? null, 'f' => $params['f'] ?? null];
    }
    $rows = sheetsQueryRows($tableId, $query, $db)['rows'];
    $line = static fn(array $fields): string => implode(',', array_map('sheetsCsvField', $fields)) . "\r\n";
    $body = "\xEF\xBB\xBF" . $line(array_map(static fn(array $c): string => sheetsCsvGuard($c['name']), $columns));
    foreach ($rows as $r) {
        $body .= $line(array_map(static fn(array $c): string => sheetsCsvExportValue($c, $r['cells'][$c['id']] ?? ''), $columns));
    }
    return [
        'filename' => $wb['slug'] . '-' . $table['slug'] . '.csv',
        'body' => $body,
        'row_count' => count($rows),
        'column_count' => count($columns),
        'view' => $view,
    ];
}
