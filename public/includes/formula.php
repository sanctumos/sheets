<?php
// Sanctum Sheets - v1 column formula engine (VISUAL-SPEC §6) and footer aggregates (§6.7).
//
// Language (§6.2): "=" expr · + - * / · & · = <> < > <= >= (non-associative) · ( ) · numbers, "text" ("" escapes a
// quote), TRUE / FALSE · [Column] refs (case-insensitive name; "]" inside a name is written "]]") · exactly ten
// functions SUM MIN MAX AVERAGE COUNT ROUND IF AND OR CONCAT. × ÷ − ≠ ≤ ≥ != are accepted and normalised. A1
// addresses, ranges and every other function are save-time errors with the exact §6.5 messages.
//
// Stored form: references are kept by column id, as `[#88]`, and the formula is re-serialised canonically
// (`= [#12] * [#13]`, upper-case function names, ASCII operators). Input accepts `[Name]` and `[#id]`, so the stored
// form can be sent back unchanged. Renaming a column never touches a formula.
//
// Evaluation (§6.3/§6.4): once per row, server-side; the result is stored as that row's cell value_text in the
// column's col_type. A per-cell error (division by zero, text in arithmetic, a deleted column, ...) stores ''.
// Recompute: that row on every row save; every row of the table when a column is created / updated / deleted.
// Stored formulas that no longer parse (pre-P2-2 opaque text) are left alone: their cells are not rewritten.

require_once __DIR__ . '/domain.php';
require_once __DIR__ . '/tables.php';
require_once __DIR__ . '/query.php';

const SHEETS_FORMULA_FUNCTIONS = ['SUM', 'MIN', 'MAX', 'AVERAGE', 'COUNT', 'ROUND', 'IF', 'AND', 'OR', 'CONCAT'];
/** name => [min args, max args|null] */
const SHEETS_FORMULA_ARITY = [
    'SUM' => [1, null], 'MIN' => [1, null], 'MAX' => [1, null], 'AVERAGE' => [1, null], 'COUNT' => [1, null],
    'ROUND' => [1, 2], 'IF' => [2, 3], 'AND' => [1, null], 'OR' => [1, null], 'CONCAT' => [1, null],
];
const SHEETS_FORMULA_MSG_A1 = "Cell addresses like C7 can't be used in formulas — use [Column name].";
const SHEETS_FORMULA_MSG_TOO_LONG = 'Formulas are limited to 2,000 characters.';
const SHEETS_FORMULA_MSG_SELECT = "Formula columns can't be Select columns.";
const SHEETS_FOOTER_AGGREGATES = ['sum', 'count', 'average', 'min', 'max'];
const SHEETS_FOOTER_BY_TYPE = [
    'number' => ['sum', 'count', 'average', 'min', 'max'],
    'date' => ['count', 'min', 'max'],
    'text' => ['count'],
    'single_select' => ['count'],
    'checkbox' => ['count'],
];

/** Save-time rejection: 400 validation.invalid_formula carrying the exact §6.5 message. */
class SheetsFormulaException extends SheetsValidationException
{
    public function __construct(string $message, string $reason = 'syntax')
    {
        parent::__construct($message, 'validation.invalid_formula', ['reason' => $reason]);
    }
}

/** Per-cell evaluation error: the cell stores '' (the message is only available when evaluating). */
class SheetsFormulaCellError extends RuntimeException
{
}

// ---------------------------------------------------------------- lexer

/** @return list<array{t:string,v:mixed,p:int,raw:string}> t: num|str|bool|ref|func|op|end; p is the 1-based character */
function sheetsFormulaLex(string $src): array
{
    if (!mb_check_encoding($src, 'UTF-8')) {
        throw new SheetsFormulaException('Formulas must be UTF-8 text.');
    }
    $ch = mb_str_split($src, 1, 'UTF-8');
    $n = count($ch);
    $out = [];
    $slice = static fn(int $a, int $b): string => implode('', array_slice($ch, $a, $b - $a));
    $isDigit = static fn(int $k): bool => $k < $n && $ch[$k] >= '0' && $ch[$k] <= '9' && strlen($ch[$k]) === 1;
    $isSpace = static fn(int $k): bool => $k < $n && preg_match('/^\s$/u', $ch[$k]) === 1;
    $ops = ['+' => '+', '-' => '-', '−' => '-', '*' => '*', '×' => '*', '/' => '/', '÷' => '/', '&' => '&', '=' => '=',
        '<' => '<', '>' => '>', '≠' => '<>', '≤' => '<=', '≥' => '>=', '(' => '(', ')' => ')', ',' => ','];
    $i = 0;
    while ($i < $n) {
        $c = $ch[$i];
        $p = $i + 1;
        if ($isSpace($i)) {
            $i++;
            continue;
        }
        if ($isDigit($i)) {
            $j = $i;
            while ($isDigit($j)) {
                $j++;
            }
            if ($j < $n && $ch[$j] === '.' && $isDigit($j + 1)) {
                $j++;
                while ($isDigit($j)) {
                    $j++;
                }
            }
            $out[] = ['t' => 'num', 'v' => $slice($i, $j), 'p' => $p, 'raw' => $slice($i, $j)];
            $i = $j;
            continue;
        }
        if ($c === '"' || $c === '[') {
            $close = $c === '"' ? '"' : ']';
            $s = '';
            $j = $i + 1;
            while (true) {
                if ($j >= $n) {
                    throw new SheetsFormulaException("Missing $close at character " . ($n + 1));
                }
                if ($ch[$j] === $close) {
                    if ($j + 1 < $n && $ch[$j + 1] === $close) {
                        $s .= $close;
                        $j += 2;
                        continue;
                    }
                    break;
                }
                $s .= $ch[$j++];
            }
            $out[] = ['t' => $c === '"' ? 'str' : 'ref', 'v' => $s, 'p' => $p, 'raw' => $slice($i, $j + 1)];
            $i = $j + 1;
            continue;
        }
        if (preg_match('/^[A-Za-z_$]$/', $c) === 1) {
            $j = $i;
            while ($j < $n && preg_match('/^[A-Za-z0-9_$.]$/', $ch[$j]) === 1) {
                $j++;
            }
            $word = $slice($i, $j);
            $k = $j;
            while ($isSpace($k)) {
                $k++;
            }
            $upper = strtoupper($word);
            if ($k < $n && $ch[$k] === '(') {
                if (!in_array($upper, SHEETS_FORMULA_FUNCTIONS, true)) {
                    throw new SheetsFormulaException("$upper isn't available. Formulas can use SUM, MIN, MAX, AVERAGE, COUNT, ROUND, IF, AND, OR and CONCAT.", 'unknown_function');
                }
                $out[] = ['t' => 'func', 'v' => $upper, 'p' => $p, 'raw' => $word];
            } elseif ($upper === 'TRUE' || $upper === 'FALSE') {
                $out[] = ['t' => 'bool', 'v' => $upper === 'TRUE', 'p' => $p, 'raw' => $word];
            } elseif (preg_match('/^\$?[A-Za-z]{1,3}\$?\d+$/', $word) === 1 || ($k < $n && $ch[$k] === ':')) {
                throw new SheetsFormulaException(SHEETS_FORMULA_MSG_A1, 'a1_reference');
            } else {
                throw new SheetsFormulaException("Unexpected \"$word\" at character $p");
            }
            $i = $j;
            continue;
        }
        $two = $c . ($ch[$i + 1] ?? '');
        if (in_array($two, ['<=', '>=', '<>', '!='], true)) {
            $out[] = ['t' => 'op', 'v' => $two === '!=' ? '<>' : $two, 'p' => $p, 'raw' => $two];
            $i += 2;
            continue;
        }
        if (!isset($ops[$c])) {
            throw new SheetsFormulaException("Unexpected \"$c\" at character $p");
        }
        $out[] = ['t' => 'op', 'v' => $ops[$c], 'p' => $p, 'raw' => $c];
        $i++;
    }
    $out[] = ['t' => 'end', 'v' => null, 'p' => $n + 1, 'raw' => ''];
    return $out;
}

// ---------------------------------------------------------------- parser

/**
 * Recursive descent over the §6.2 grammar. AST nodes: num{v} str{v} bool{v} ref{id} neg{e} group{e}
 * bin{op,l,r} call{f,args}. $resolve(string $name, int $pos): int maps a [ref] to a column id (or throws).
 */
final class SheetsFormulaParser
{
    private int $i = 0;

    /** @param list<array> $tokens */
    public function __construct(private array $tokens, private \Closure $resolve)
    {
    }

    public function parse(): array
    {
        $first = $this->next();
        if ($first['t'] !== 'op' || $first['v'] !== '=') {
            throw new SheetsFormulaException('Formulas start with "=".');
        }
        $e = $this->expr();
        if ($this->peek()['t'] !== 'end') {
            throw $this->unexpected($this->peek());
        }
        return $e;
    }

    private function peek(): array
    {
        return $this->tokens[$this->i];
    }

    private function next(): array
    {
        return $this->tokens[$this->i++];
    }

    private function isOp(string ...$ops): bool
    {
        $t = $this->peek();
        return $t['t'] === 'op' && in_array($t['v'], $ops, true);
    }

    private function unexpected(array $t): SheetsFormulaException
    {
        return new SheetsFormulaException($t['t'] === 'end'
            ? "Unexpected end of formula at character {$t['p']}"
            : "Unexpected \"{$t['raw']}\" at character {$t['p']}");
    }

    private function expectClose(): void
    {
        if (!$this->isOp(')')) {
            throw new SheetsFormulaException('Missing ) at character ' . $this->peek()['p']);
        }
        $this->i++;
    }

    private function expr(): array
    {
        $l = $this->concat();
        if ($this->isOp('=', '<>', '<', '>', '<=', '>=')) {
            $op = $this->next()['v'];
            $l = ['k' => 'bin', 'op' => $op, 'l' => $l, 'r' => $this->concat()];
        }
        return $l;
    }

    private function concat(): array
    {
        $l = $this->additive();
        while ($this->isOp('&')) {
            $this->i++;
            $l = ['k' => 'bin', 'op' => '&', 'l' => $l, 'r' => $this->additive()];
        }
        return $l;
    }

    private function additive(): array
    {
        $l = $this->term();
        while ($this->isOp('+', '-')) {
            $op = $this->next()['v'];
            $l = ['k' => 'bin', 'op' => $op, 'l' => $l, 'r' => $this->term()];
        }
        return $l;
    }

    private function term(): array
    {
        $l = $this->unary();
        while ($this->isOp('*', '/')) {
            $op = $this->next()['v'];
            $l = ['k' => 'bin', 'op' => $op, 'l' => $l, 'r' => $this->unary()];
        }
        return $l;
    }

    private function unary(): array
    {
        if ($this->isOp('-')) {
            $this->i++;
            return ['k' => 'neg', 'e' => $this->unary()];
        }
        return $this->primary();
    }

    private function primary(): array
    {
        $t = $this->next();
        switch ($t['t']) {
            case 'num':
            case 'str':
            case 'bool':
                return ['k' => $t['t'], 'v' => $t['v']];
            case 'ref':
                return ['k' => 'ref', 'id' => ($this->resolve)((string)$t['v'], $t['p'])];
            case 'func':
                $this->i++; // "(" (the lexer only emits func when one follows)
                $args = [];
                if (!$this->isOp(')')) {
                    $args[] = $this->expr();
                    while ($this->isOp(',')) {
                        $this->i++;
                        $args[] = $this->expr();
                    }
                }
                $this->expectClose();
                [$min, $max] = SHEETS_FORMULA_ARITY[$t['v']];
                if (count($args) < $min || ($max !== null && count($args) > $max)) {
                    throw new SheetsFormulaException($t['v'] . ($max === null ? ' needs at least one argument.' : " takes $min or $max arguments."), 'arity');
                }
                return ['k' => 'call', 'f' => $t['v'], 'args' => $args];
        }
        if ($t['t'] === 'op' && $t['v'] === '(') {
            $e = $this->expr();
            $this->expectClose();
            return ['k' => 'group', 'e' => $e];
        }
        throw $this->unexpected($t);
    }
}

/** Parse $src (no length / column checks) with a reference resolver. */
function sheetsFormulaParse(string $src, \Closure $resolve): array
{
    return (new SheetsFormulaParser(sheetsFormulaLex($src), $resolve))->parse();
}

/** @return list<int> distinct referenced column ids, in first-use order */
function sheetsFormulaRefs(array $node): array
{
    $ids = [];
    $walk = static function (array $n) use (&$walk, &$ids): void {
        if ($n['k'] === 'ref') {
            $ids[$n['id']] = true;
        }
        foreach (['e', 'l', 'r'] as $k) {
            if (isset($n[$k])) {
                $walk($n[$k]);
            }
        }
        foreach ($n['args'] ?? [] as $a) {
            $walk($a);
        }
    };
    $walk($node);
    return array_keys($ids);
}

/** Canonical text. $refText(int $id): string renders a reference (stored: [#id]; display: [Name]). */
function sheetsFormulaSerialize(array $node, ?\Closure $refText = null): string
{
    $refText ??= static fn(int $id): string => "[#$id]";
    $s = static fn(array $n): string => sheetsFormulaSerialize($n, $refText);
    return match ($node['k']) {
        'num' => (string)$node['v'],
        'str' => '"' . str_replace('"', '""', $node['v']) . '"',
        'bool' => $node['v'] ? 'TRUE' : 'FALSE',
        'ref' => $refText($node['id']),
        'neg' => '-' . $s($node['e']),
        'group' => '(' . $s($node['e']) . ')',
        'bin' => $s($node['l']) . ' ' . $node['op'] . ' ' . $s($node['r']),
        default => $node['f'] . '(' . implode(', ', array_map($s, $node['args'])) . ')', // call
    };
}

function sheetsFormulaRefName(string $name): string
{
    return '[' . str_replace(']', ']]', $name) . ']';
}

/** Formula text with references rendered by column name (deleted columns stay as [#id]). */
function sheetsFormulaDisplay(string $stored, array $columns): ?string
{
    $ast = sheetsFormulaParseStored($stored, $columns);
    if ($ast === null) {
        return null;
    }
    $byId = array_column($columns, null, 'id');
    return '= ' . sheetsFormulaSerialize($ast, static fn(int $id): string =>
        isset($byId[$id]) ? sheetsFormulaRefName($byId[$id]['name']) : "[#$id]");
}

/** AST of a stored formula ([#id] refs resolve even for deleted columns), or null when it does not parse. */
function sheetsFormulaParseStored(string $stored, array $columns): ?array
{
    try {
        return sheetsFormulaParse($stored, static function (string $name) use ($columns): int {
            if (preg_match('/^#(\d{1,18})$/', trim($name), $m) === 1) {
                return (int)$m[1];
            }
            return sheetsFormulaFindColumn($name, $columns)['id'] ?? throw new SheetsFormulaException("Unknown column [$name]", 'unknown_column');
        });
    } catch (SheetsFormulaException) {
        return null;
    }
}

/** Column whose name matches case-insensitively (first in sort order), or null. */
function sheetsFormulaFindColumn(string $name, array $columns): ?array
{
    $want = mb_strtolower(trim($name), 'UTF-8');
    foreach ($columns as $c) {
        if (mb_strtolower(trim((string)$c['name']), 'UTF-8') === $want) {
            return $c;
        }
    }
    return null;
}

// ---------------------------------------------------------------- compile (save-time validation)

/**
 * Validate a formula for column $self of a table and return its stored form.
 *
 * @param list<array> $columns the table's columns (shaped), as they are before this save
 * @param array{id:?int,name:string,col_type:string} $self the column being saved (id null on create)
 * @return array{formula:string, display:string, references:list<int>, ast:array}
 */
function sheetsFormulaCompile(mixed $src, array $columns, array $self): array
{
    if (!is_string($src)) {
        throw new SheetsFormulaException('formula must be a string.', 'type');
    }
    if (mb_strlen($src) > SHEETS_MAX_FORMULA_LENGTH) {
        throw new SheetsFormulaException(SHEETS_FORMULA_MSG_TOO_LONG, 'too_long');
    }
    if ($self['col_type'] === 'single_select') {
        throw new SheetsFormulaException(SHEETS_FORMULA_MSG_SELECT, 'select_result');
    }
    $byId = array_column($columns, null, 'id');
    $selfId = $self['id'] ?? 0; // 0 marks the not-yet-created column
    $ast = sheetsFormulaParse(trim($src), static function (string $name) use ($byId, $columns, $self, $selfId): int {
        if (preg_match('/^#(\d{1,18})$/', trim($name), $m) === 1 && isset($byId[(int)$m[1]])) {
            return (int)$m[1];
        }
        $col = sheetsFormulaFindColumn($name, $columns);
        if ($col !== null) {
            return $col['id'];
        }
        if (mb_strtolower(trim($name), 'UTF-8') === mb_strtolower(trim($self['name']), 'UTF-8')) {
            return $selfId;
        }
        throw new SheetsFormulaException("Unknown column [$name]", 'unknown_column');
    });

    // Cycles: follow formula columns' references from this column back to itself.
    $names = array_map(static fn(array $c): string => (string)$c['name'], $byId);
    $names[$selfId] = $self['name'];
    $deps = [$selfId => sheetsFormulaRefs($ast)];
    foreach ($columns as $c) {
        if ($c['id'] !== $selfId && $c['formula'] !== null) {
            $other = sheetsFormulaParseStored($c['formula'], $columns);
            $deps[$c['id']] = $other === null ? [] : sheetsFormulaRefs($other);
        }
    }
    $path = sheetsFormulaFindCycle($selfId, $deps);
    if ($path !== null) {
        $parts = array_map(static fn(int $id): string => $names[$id] ?? "#$id", $path);
        $msg = array_shift($parts) . ' uses ' . implode(', which uses ', $parts) . '.';
        throw new SheetsFormulaException($msg, 'cycle');
    }

    // Static type check of comparisons, when the column types make it knowable.
    $types = array_map(static fn(array $c): string => (string)$c['col_type'], $byId);
    $types[$selfId] = $self['col_type'];
    sheetsFormulaStaticType($ast, $types);

    $display = '= ' . sheetsFormulaSerialize($ast, static fn(int $id): string => sheetsFormulaRefName($names[$id] ?? "#$id"));
    return ['formula' => '= ' . sheetsFormulaSerialize($ast), 'display' => $display, 'references' => sheetsFormulaRefs($ast), 'ast' => $ast];
}

/**
 * Shortest path start -> ... -> start through $deps, or null.
 *
 * @param array<int,list<int>> $deps
 * @return list<int>|null
 */
function sheetsFormulaFindCycle(int $start, array $deps): ?array
{
    $queue = [[$start]];
    $seen = [];
    while ($queue !== []) {
        $path = array_shift($queue);
        foreach ($deps[end($path)] ?? [] as $next) {
            if ($next === $start) {
                return [...$path, $start];
            }
            if (!isset($seen[$next])) {
                $seen[$next] = true;
                $queue[] = [...$path, $next];
            }
        }
    }
    return null;
}

/** Static type: n (number) s (text) d (date) b (boolean) ? (unknown). Throws on a knowable comparison mismatch. */
function sheetsFormulaStaticType(array $n, array $colTypes): string
{
    $t = static fn(array $x): string => sheetsFormulaStaticType($x, $colTypes);
    switch ($n['k']) {
        case 'num':
            return 'n';
        case 'str':
            return 's';
        case 'bool':
            return 'b';
        case 'ref':
            return match ($colTypes[$n['id']] ?? null) { 'number' => 'n', 'date' => 'd', 'checkbox' => 'b', null => '?', default => 's' };
        case 'neg':
            $t($n['e']);
            return 'n';
        case 'group':
            return $t($n['e']);
        case 'bin':
            $l = $t($n['l']);
            $r = $t($n['r']);
            if (in_array($n['op'], ['=', '<>', '<', '>', '<=', '>='], true)) {
                $isoLit = static fn(array $x): bool => $x['k'] === 'str' && sheetsQueryIsDate($x['v']);
                $ok = $l === '?' || $r === '?' || $l === $r
                    || ($l === 'd' && $r === 's' && $isoLit($n['r'])) || ($r === 'd' && $l === 's' && $isoLit($n['l']));
                if (!$ok) {
                    throw new SheetsFormulaException("Can't compare " . sheetsFormulaTypeName($l) . ' with ' . sheetsFormulaTypeName($r), 'type');
                }
                return 'b';
            }
            if ($n['op'] === '&') {
                return 's';
            }
            if ($n['op'] === '-' && $l === 'd' && $r === 'd') {
                return 'n';
            }
            if (($n['op'] === '+' || $n['op'] === '-') && ($l === 'd' || $r === 'd')) {
                return 'd';
            }
            return 'n';
        default: // call
            $args = array_map($t, $n['args']);
            return match ($n['f']) {
                'AND', 'OR' => 'b',
                'CONCAT' => 's',
                'MIN', 'MAX' => $args[0] === 'd' ? 'd' : ($args[0] === '?' ? '?' : 'n'),
                'IF' => ($args[1] === ($args[2] ?? 's')) ? $args[1] : '?',
                default => 'n', // SUM AVERAGE COUNT ROUND
            };
    }
}

function sheetsFormulaTypeName(string $t): string
{
    return ['n' => 'Number', 's' => 'Text', 'd' => 'Date', 'b' => 'Checkbox'][$t];
}

// ---------------------------------------------------------------- values

/** Plain decimal text: at most 14 fractional digits, trailing zeros trimmed (the stored number form). */
function sheetsFormulaFormatNumber(float $v): string
{
    $s = rtrim(rtrim(number_format($v, 14, '.', ''), '0'), '.');
    return $s === '-0' ? '0' : $s;
}

function sheetsFormulaDays(string $iso): int
{
    [$y, $m, $d] = array_map('intval', explode('-', $iso));
    return intdiv((new DateTimeImmutable('@0'))->setDate($y, $m, $d)->getTimestamp(), 86400);
}

function sheetsFormulaIsoDate(int $days): string
{
    return (new DateTimeImmutable('@' . ($days * 86400)))->format('Y-m-d');
}

function sheetsFormulaNum(?float $v): array
{
    if ($v !== null && !is_finite($v)) {
        throw new SheetsFormulaCellError('Number is too large');
    }
    return ['t' => 'n', 'v' => $v];
}

function sheetsFormulaDate(?int $days): array
{
    if ($days !== null && ($days < -719162 || $days > 2932896)) { // 0001-01-01 .. 9999-12-31
        throw new SheetsFormulaCellError("Result isn't a date");
    }
    return ['t' => 'd', 'v' => $days];
}

/** Typed value of a stored cell string for column $col (§6.3). */
function sheetsFormulaReadValue(array $col, string $s): array
{
    return match ($col['col_type']) {
        'number' => ['t' => 'n', 'v' => sheetsQueryIsNumber(trim($s)) ? (float)$s : null],
        'date' => ['t' => 'd', 'v' => sheetsQueryIsDate(trim($s)) ? sheetsFormulaDays(trim($s)) : null],
        'checkbox' => ['t' => 'b', 'v' => $s === '1'],
        default => ['t' => 's', 'v' => $s],
    };
}

/** Text of a value under the & rules. */
function sheetsFormulaText(array $v): string
{
    return match ($v['t']) {
        'n' => $v['v'] === null ? '' : sheetsFormulaFormatNumber($v['v']),
        'd' => $v['v'] === null ? '' : sheetsFormulaIsoDate($v['v']),
        'b' => $v['v'] ? 'TRUE' : 'FALSE',
        default => $v['v'],
    };
}

function sheetsFormulaIsEmpty(array $v): bool
{
    return $v['v'] === null || $v['v'] === '' || $v['v'] === false;
}

/** Store $v in $col's result type (§6.3 "Storing the result"). */
function sheetsFormulaStore(array $v, array $col): string
{
    $emptyText = $v['t'] === 's' && $v['v'] === '';
    switch ($col['col_type']) {
        case 'number':
            if ($v['t'] === 'b') {
                return $v['v'] ? '1' : '0';
            }
            if ($v['t'] !== 'n' && !$emptyText) {
                throw new SheetsFormulaCellError("Result isn't a number");
            }
            $s = sheetsFormulaText($v);
            if (strlen($s) > 64) {
                throw new SheetsFormulaCellError('Number is too large');
            }
            return $s;
        case 'date':
            if ($v['t'] === 'd' || $emptyText || ($v['t'] === 's' && sheetsQueryIsDate($v['v']))) {
                return sheetsFormulaText($v);
            }
            throw new SheetsFormulaCellError("Result isn't a date");
        case 'checkbox':
            if ($v['t'] === 'b') {
                return $v['v'] ? '1' : '0';
            }
            if ($emptyText) {
                return '';
            }
            throw new SheetsFormulaCellError("Result isn't TRUE or FALSE");
        case 'text':
            $s = sheetsFormulaText($v);
            if (mb_strlen($s) > SHEETS_MAX_CELL_TEXT) {
                throw new SheetsFormulaCellError('Result is too long');
            }
            return $s;
        default:
            throw new SheetsFormulaCellError(SHEETS_FORMULA_MSG_SELECT);
    }
}

/** Half away from zero on the decimal (stored-form) digits, so 2.675 rounds to 2.68. */
function sheetsFormulaRound(float $x, int $digits): float
{
    $s = sheetsFormulaFormatNumber($x);
    $neg = str_starts_with($s, '-');
    [$int, $frac] = array_pad(explode('.', ltrim($s, '-'), 2), 2, '');
    if (strlen($frac) <= $digits) {
        return $x;
    }
    $keep = $int . substr($frac, 0, $digits);
    if ($frac[$digits] >= '5') {
        for ($k = strlen($keep) - 1; $k >= 0; $k--) {
            if ($keep[$k] !== '9') {
                $keep[$k] = (string)((int)$keep[$k] + 1);
                break;
            }
            $keep[$k] = '0';
        }
        if ($k < 0) {
            $keep = '1' . $keep;
        }
    }
    $intLen = strlen($keep) - $digits;
    $out = substr($keep, 0, $intLen) . ($digits > 0 ? '.' . substr($keep, $intLen) : '');
    return (float)(($neg ? '-' : '') . $out);
}

// ---------------------------------------------------------------- evaluator

/**
 * Evaluate one AST node. $read(int $columnId): string returns a referenced column's stored value for this row
 * (throws SheetsFormulaCellError for a deleted column); $cols is the table's columns by id.
 */
function sheetsFormulaEval(array $n, \Closure $read, array $cols): array
{
    $ev = static fn(array $x): array => sheetsFormulaEval($x, $read, $cols);
    $num = static function (array $v, array $node) use ($cols): float {
        if ($v['t'] === 'n') {
            return $v['v'] ?? 0.0;
        }
        if ($v['t'] === 'b') {
            return $v['v'] ? 1.0 : 0.0;
        }
        throw new SheetsFormulaCellError('Not a number: ' . match ($node['k']) {
            'ref' => sheetsFormulaRefName((string)($cols[$node['id']]['name'] ?? '#' . $node['id'])),
            'str' => '"' . $node['v'] . '"',
            default => sheetsFormulaText($v),
        });
    };
    switch ($n['k']) {
        case 'num':
            return ['t' => 'n', 'v' => (float)$n['v']];
        case 'str':
            return ['t' => 's', 'v' => $n['v']];
        case 'bool':
            return ['t' => 'b', 'v' => $n['v']];
        case 'ref':
            if (!isset($cols[$n['id']])) {
                throw new SheetsFormulaCellError("[#{$n['id']}] was deleted");
            }
            return sheetsFormulaReadValue($cols[$n['id']], $read($n['id']));
        case 'group':
            return $ev($n['e']);
        case 'neg':
            return sheetsFormulaNum(-$num($ev($n['e']), $n['e']));
        case 'bin':
            $a = $ev($n['l']);
            $b = $ev($n['r']);
            switch ($n['op']) {
                case '&':
                    return ['t' => 's', 'v' => sheetsFormulaText($a) . sheetsFormulaText($b)];
                case '+':
                case '-':
                    if ($a['t'] === 'd' && $b['t'] === 'd') {
                        if ($n['op'] === '+') {
                            throw new SheetsFormulaCellError("Can't add two dates");
                        }
                        return sheetsFormulaNum($a['v'] === null || $b['v'] === null ? null : (float)($a['v'] - $b['v']));
                    }
                    if ($a['t'] === 'd') {
                        $k = (int)floor($num($b, $n['r']));
                        return sheetsFormulaDate($a['v'] === null ? null : $a['v'] + ($n['op'] === '+' ? $k : -$k));
                    }
                    if ($b['t'] === 'd') {
                        if ($n['op'] === '-') {
                            throw new SheetsFormulaCellError("Can't subtract a date from a number");
                        }
                        return sheetsFormulaDate($b['v'] === null ? null : $b['v'] + (int)floor($num($a, $n['l'])));
                    }
                    $x = $num($a, $n['l']);
                    $y = $num($b, $n['r']);
                    return sheetsFormulaNum($n['op'] === '+' ? $x + $y : $x - $y);
                case '*':
                    return sheetsFormulaNum($num($a, $n['l']) * $num($b, $n['r']));
                case '/':
                    $y = $num($b, $n['r']);
                    $x = $num($a, $n['l']);
                    if ($y == 0.0) {
                        throw new SheetsFormulaCellError('Division by zero');
                    }
                    return sheetsFormulaNum($x / $y);
                default:
                    return ['t' => 'b', 'v' => sheetsFormulaCompare($a, $b, $n['op'])];
            }
    }
    // call
    $f = $n['f'];
    if ($f === 'IF') {
        $test = $ev($n['args'][0]);
        if ($test['t'] !== 'b') {
            throw new SheetsFormulaCellError('IF needs TRUE or FALSE');
        }
        $branch = $test['v'] ? $n['args'][1] : ($n['args'][2] ?? null);
        return $branch === null ? ['t' => 's', 'v' => ''] : $ev($branch);
    }
    $vals = array_map($ev, $n['args']);
    switch ($f) {
        case 'COUNT':
            return ['t' => 'n', 'v' => (float)count(array_filter($vals, static fn(array $v): bool => !sheetsFormulaIsEmpty($v)))];
        case 'CONCAT':
            return ['t' => 's', 'v' => implode('', array_map('sheetsFormulaText', $vals))];
        case 'AND':
        case 'OR':
            foreach ($vals as $v) {
                if ($v['t'] !== 'b') {
                    throw new SheetsFormulaCellError("$f needs TRUE or FALSE values");
                }
            }
            $bools = array_column($vals, 'v');
            return ['t' => 'b', 'v' => $f === 'AND' ? !in_array(false, $bools, true) : in_array(true, $bools, true)];
        case 'ROUND':
            if ($vals[0]['t'] === 'n' && $vals[0]['v'] === null) {
                return $vals[0];
            }
            $x = $num($vals[0], $n['args'][0]);
            $d = isset($vals[1]) ? $num($vals[1], $n['args'][1]) : 0.0;
            if ($d < 0 || $d > 10 || $d != floor($d)) {
                throw new SheetsFormulaCellError('ROUND digits must be a whole number from 0 to 10');
            }
            return sheetsFormulaNum(sheetsFormulaRound($x, (int)$d));
    }
    // SUM AVERAGE MIN MAX: empty values are ignored
    $kind = null;
    $list = [];
    foreach ($vals as $i => $v) {
        $isDate = $v['t'] === 'd';
        if ($isDate && ($f === 'SUM' || $f === 'AVERAGE')) {
            throw new SheetsFormulaCellError('Not a number: ' . sheetsFormulaText($v));
        }
        if ($kind !== null && $kind !== ($isDate ? 'd' : 'n')) {
            throw new SheetsFormulaCellError("$f can't mix numbers and dates");
        }
        $kind = $isDate ? 'd' : 'n';
        if ($isDate) {
            if ($v['v'] !== null) {
                $list[] = $v['v'];
            }
        } elseif (!($v['t'] === 'n' && $v['v'] === null)) {
            $list[] = $num($v, $n['args'][$i]);
        }
    }
    if ($f === 'SUM') {
        return sheetsFormulaNum((float)array_sum($list));
    }
    if ($list === []) {
        return $kind === 'd' ? ['t' => 'd', 'v' => null] : ['t' => 'n', 'v' => null];
    }
    $r = match ($f) { 'AVERAGE' => array_sum($list) / count($list), 'MIN' => min($list), default => max($list) };
    return $kind === 'd' ? ['t' => 'd', 'v' => (int)$r] : sheetsFormulaNum((float)$r);
}

/** Same-type comparison (§6.3). An ISO text compared with a Date is read as a date. */
function sheetsFormulaCompare(array $a, array $b, string $op): bool
{
    if ($a['t'] === 's' && $b['t'] === 'd' && sheetsQueryIsDate($a['v'])) {
        $a = ['t' => 'd', 'v' => sheetsFormulaDays($a['v'])];
    } elseif ($b['t'] === 's' && $a['t'] === 'd' && sheetsQueryIsDate($b['v'])) {
        $b = ['t' => 'd', 'v' => sheetsFormulaDays($b['v'])];
    }
    if ($a['t'] !== $b['t']) {
        throw new SheetsFormulaCellError("Can't compare " . sheetsFormulaTypeName($a['t']) . ' with ' . sheetsFormulaTypeName($b['t']));
    }
    if ($a['t'] === 'd' && ($a['v'] === null || $b['v'] === null)) {
        $same = $a['v'] === $b['v'];
        return $op === '=' ? $same : ($op === '<>' && !$same);
    }
    $cmp = match ($a['t']) {
        'n' => sheetsFormulaNumCmp($a['v'] ?? 0.0, $b['v'] ?? 0.0),
        's' => strcmp(mb_strtolower($a['v'], 'UTF-8'), mb_strtolower($b['v'], 'UTF-8')),
        default => $a['v'] <=> $b['v'], // d, b
    };
    return match ($op) { '=' => $cmp === 0, '<>' => $cmp !== 0, '<' => $cmp < 0, '>' => $cmp > 0, '<=' => $cmp <= 0, default => $cmp >= 0 };
}

/** Numbers equal when they agree to ~12 significant digits (so 0.1 + 0.2 = 0.3). */
function sheetsFormulaNumCmp(float $x, float $y): int
{
    return abs($x - $y) <= 1e-12 * max(1.0, abs($x), abs($y)) ? 0 : ($x <=> $y);
}

// ---------------------------------------------------------------- table integration

/** @return array<int,array> formula column id => AST (columns whose stored formula parses) */
function sheetsFormulaPlans(array $columns): array
{
    $plans = [];
    foreach ($columns as $c) {
        if ($c['formula'] !== null) {
            $ast = sheetsFormulaParseStored($c['formula'], $columns);
            if ($ast !== null) {
                $plans[$c['id']] = $ast;
            }
        }
    }
    return $plans;
}

/**
 * Evaluate every formula column for one row, formula-on-formula in dependency order.
 *
 * @param array<int,array> $plans column id => AST
 * @param array<int,array> $cols columns by id
 * @param array<int,string> $cells column id => stored value
 * @return array<int,array{value:string,error:?string}>
 */
function sheetsFormulaEvaluateRow(array $plans, array $cols, array $cells): array
{
    $results = [];
    $active = [];
    $read = null;
    $read = static function (int $id) use (&$read, &$results, &$active, $plans, $cols, $cells): string {
        if (!isset($plans[$id])) {
            return $cells[$id] ?? '';
        }
        if (!isset($results[$id])) {
            if (isset($active[$id])) {
                throw new SheetsFormulaCellError('Circular reference');
            }
            $active[$id] = true;
            try {
                $results[$id] = ['value' => sheetsFormulaStore(sheetsFormulaEval($plans[$id], $read, $cols), $cols[$id]), 'error' => null];
            } catch (SheetsFormulaCellError $e) {
                $results[$id] = ['value' => '', 'error' => $e->getMessage()];
            } finally {
                unset($active[$id]);
            }
        }
        return $results[$id]['value'];
    };
    foreach (array_keys($plans) as $id) {
        $read($id);
    }
    return $results;
}

/**
 * Recompute formula cells of $rowIds (null = every row of the table) and write the ones that changed. Runs in the
 * caller's transaction; the caller owns FTS sync and versions.
 *
 * @return list<int> ids of rows whose formula values changed
 */
function sheetsFormulaRecompute(int $tableId, ?array $rowIds, PDO $db): array
{
    $columns = sheetsListColumns($tableId, $db);
    $plans = sheetsFormulaPlans($columns);
    if ($plans === []) {
        return [];
    }
    if ($rowIds === null) {
        $stmt = $db->prepare('SELECT id FROM sheet_rows WHERE table_id = :t ORDER BY id');
        $stmt->execute([':t' => $tableId]);
        $rowIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }
    $cols = array_column($columns, null, 'id');
    $changed = [];
    foreach (array_chunk($rowIds, 500) as $chunk) {
        foreach (sheetsLoadRowCells($chunk, $db) as $rowId => $cells) {
            $patch = [];
            foreach (sheetsFormulaEvaluateRow($plans, $cols, $cells) as $colId => $r) {
                if (($cells[$colId] ?? null) !== $r['value']) {
                    $patch[$colId] = $r['value'];
                }
            }
            if ($patch !== []) {
                sheetsWriteCells($rowId, $patch, $db);
                $changed[] = $rowId;
            }
        }
    }
    return $changed;
}

/**
 * Dry-run validation for the formula editor. Input: formula, optional column_id (the column being edited, for
 * self-reference and cycle checks), name (a new column's name) and col_type (result type; default the column's
 * type, else number). Never writes.
 *
 * @return array{valid:bool, formula?:string, display?:string, references?:list<int>, error?:array{code:string,message:string,reason:string}}
 */
function sheetsValidateFormula(int $tableId, array $in, ?PDO $db = null): array
{
    $db = $db ?? sheetsGetDb();
    sheetsRequireTable($tableId, $db);
    $columns = sheetsListColumns($tableId, $db);
    $self = ['id' => null, 'name' => is_string($in['name'] ?? null) ? $in['name'] : '', 'col_type' => 'number'];
    if (isset($in['column_id']) && $in['column_id'] !== '') {
        $col = array_column($columns, null, 'id')[(int)$in['column_id']] ?? throw new SheetsNotFoundException('Column not found.', 'column.not_found');
        $self = ['id' => $col['id'], 'name' => $col['name'], 'col_type' => $col['col_type']];
    }
    if (isset($in['col_type']) && $in['col_type'] !== '') {
        $self['col_type'] = sheetsCleanColumnType($in['col_type']);
    }
    try {
        $out = sheetsFormulaCompile($in['formula'] ?? null, $columns, $self);
    } catch (SheetsFormulaException $e) {
        return ['valid' => false, 'error' => ['code' => $e->errorCode, 'message' => $e->getMessage(), 'reason' => $e->details['reason']]];
    }
    return ['valid' => true, 'formula' => $out['formula'], 'display' => $out['display'], 'references' => $out['references']];
}

// ---------------------------------------------------------------- footer aggregates (§6.7)

/** Footer choice for a column type: null for none; 400 validation.invalid_footer when not valid for the type. */
function sheetsNormalizeFooter(string $type, mixed $v): ?string
{
    if ($v === null || $v === '' || (is_string($v) && strtolower(trim($v)) === 'none')) {
        return null;
    }
    $agg = is_string($v) ? strtolower(trim($v)) : '';
    if (!in_array($agg, SHEETS_FOOTER_BY_TYPE[$type] ?? [], true)) {
        throw new SheetsValidationException(
            'footer for a ' . $type . ' column must be one of: none, ' . implode(', ', SHEETS_FOOTER_BY_TYPE[$type] ?? []) . '.',
            'validation.invalid_footer'
        );
    }
    return $agg;
}

/**
 * Aggregate one column's stored values (§6.7). Count: non-empty cells (checkbox: checked). Sum/Average/Min/Max on
 * numbers skip empties; Min/Max on dates compare ISO strings. Empty set: Sum 0, others null.
 *
 * @param list<string> $values
 */
function sheetsFooterAggregate(array $column, string $agg, array $values): string|int|null
{
    if ($agg === 'count') {
        return count(array_filter($values, $column['col_type'] === 'checkbox'
            ? static fn(string $v): bool => $v === '1'
            : static fn(string $v): bool => trim($v) !== ''));
    }
    if ($column['col_type'] === 'date') {
        $dates = array_values(array_filter($values, 'sheetsQueryIsDate'));
        return $dates === [] ? null : ($agg === 'min' ? min($dates) : max($dates));
    }
    $nums = array_map('floatval', array_values(array_filter($values, static fn(string $v): bool => sheetsQueryIsNumber(trim($v)))));
    if ($agg === 'sum') {
        return sheetsFormulaFormatNumber((float)array_sum($nums));
    }
    if ($nums === []) {
        return null;
    }
    return sheetsFormulaFormatNumber(match ($agg) { 'average' => array_sum($nums) / count($nums), 'min' => min($nums), default => max($nums) });
}

/**
 * Footer values of a table over the rows matching the personal filter (`f`, as list-rows; the whole matched set, not
 * a window). Only columns with a footer are returned. Formula columns also report `errors`: matched rows whose
 * formula fails (their stored cell is empty and is skipped by the aggregate).
 *
 * @return array{footers: list<array{column_id:int,slug:string,aggregate:string,value:string|int|null,errors:?int}>,
 *               matched:int, total:int, filters: list<array{column:string,op:string,value:mixed}>}
 */
function sheetsTableFooter(int $tableId, array $params = [], ?PDO $db = null): array
{
    $db = $db ?? sheetsGetDb();
    sheetsRequireTable($tableId, $db);
    $columns = sheetsListColumns($tableId, $db);
    $filters = sheetsParseFilters($params['f'] ?? $params['filters'] ?? null, $columns);
    $q = sheetsQuerySql($tableId, $filters, null, $db);
    $count = static function (string $sql, array $bind) use ($db): int {
        $stmt = $db->prepare($sql);
        $stmt->execute($bind);
        return (int)$stmt->fetchColumn();
    };
    $total = $count('SELECT COUNT(*) FROM sheet_rows WHERE table_id = :t', [':t' => $tableId]);
    $matched = $filters === [] ? $total : $count('SELECT COUNT(*) ' . $q['from'], $q['bind']);

    $withFooter = array_values(array_filter($columns, static fn(array $c): bool => $c['footer'] !== null));
    $errors = sheetsFooterFormulaErrors($withFooter, $columns, $q, $db);
    $footers = [];
    foreach ($withFooter as $c) {
        $stmt = $db->prepare("SELECT value_text FROM sheet_cells WHERE column_id = :fc AND row_id IN (SELECT r.id {$q['from']})");
        $stmt->execute($q['bind'] + [':fc' => $c['id']]);
        $values = array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        $footers[] = [
            'column_id' => $c['id'],
            'slug' => $c['slug'],
            'aggregate' => $c['footer'],
            'value' => sheetsFooterAggregate($c, $c['footer'], $values),
            'errors' => $errors[$c['id']] ?? null,
        ];
    }
    return [
        'footers' => $footers,
        'matched' => $matched,
        'total' => $total,
        'filters' => array_map(static fn(array $f): array => ['column' => $f['column']['slug'], 'op' => $f['op'], 'value' => $f['value']], $filters),
    ];
}

/** @return array<int,int> formula footer column id => matched rows whose formula errors */
function sheetsFooterFormulaErrors(array $footerCols, array $columns, array $q, PDO $db): array
{
    $plans = sheetsFormulaPlans($columns);
    $want = array_values(array_filter(array_column($footerCols, 'id'), static fn(int $id): bool => isset($plans[$id])));
    if ($want === []) {
        return [];
    }
    $out = array_fill_keys($want, 0);
    $stmt = $db->prepare("SELECT r.id {$q['from']}");
    $stmt->execute($q['bind']);
    $cols = array_column($columns, null, 'id');
    foreach (array_chunk(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)), 500) as $chunk) {
        foreach (sheetsLoadRowCells($chunk, $db) as $cells) {
            $res = sheetsFormulaEvaluateRow($plans, $cols, $cells);
            foreach ($want as $id) {
                if ($res[$id]['error'] !== null) {
                    $out[$id]++;
                }
            }
        }
    }
    return $out;
}
