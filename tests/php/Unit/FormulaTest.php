<?php
declare(strict_types=1);

namespace SanctumSheets\Tests\Unit;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use SanctumSheets\Tests\TestCase;

final class FormulaTest extends TestCase
{
    private const A1 = "Cell addresses like C7 can't be used in formulas — use [Column name].";
    private const FN = " isn't available. Formulas can use SUM, MIN, MAX, AVERAGE, COUNT, ROUND, IF, AND, OR and CONCAT.";

    private PDO $db;
    private int $wbId;
    private int $tid;
    /** @var array<string,array> slug => column */
    private array $cols = [];

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['__sheets_test_mode'] = true;
        $_GET = [];
        require_once __DIR__ . '/../../../public/includes/search.php';
        require_once __DIR__ . '/../../../public/includes/formula.php';
        $this->db = $this->memDb();
        $GLOBALS['__sheets_db'] = $this->db;
        sheetsCreateUser(['username' => 'alice', 'email' => 'alice@example.com', 'password' => 'password-123'], $this->db);
        $this->wbId = sheetsCreateWorkbook(['title' => 'Budget'], 1, $this->db)['id'];
        $this->tid = sheetsCreateTable($this->wbId, ['name' => 'Lines', 'expected_version' => 1], 1, $this->db)['table']['id'];
        foreach ([
            ['name' => 'Name'],
            ['name' => 'First'],
            ['name' => 'Last'],
            ['name' => 'Price', 'col_type' => 'number'],
            ['name' => 'Qty', 'col_type' => 'number'],
            ['name' => 'Spent', 'col_type' => 'number'],
            ['name' => 'Budget', 'col_type' => 'number'],
            ['name' => 'Close', 'col_type' => 'date'],
            ['name' => 'Start', 'col_type' => 'date'],
            ['name' => 'Done', 'col_type' => 'checkbox'],
            ['name' => 'Paid', 'col_type' => 'checkbox'],
            ['name' => 'Stage', 'col_type' => 'single_select', 'options' => [['label' => 'Lead', 'slot' => 1], ['label' => 'Won', 'slot' => 4]]],
            ['name' => 'Odd]Name', 'slug' => 'odd', 'col_type' => 'number'],
        ] as $def) {
            $this->addColumn($def);
        }
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__sheets_test_mode']);
        $_GET = [];
        parent::tearDown();
    }

    private function v(): int
    {
        return sheetsRequireWorkbook($this->wbId, true, $this->db)['version'];
    }

    private function addColumn(array $def): array
    {
        $col = sheetsCreateColumn($this->tid, $def + ['expected_version' => $this->v()], 1, $this->db)['column'];
        $this->cols[$col['slug']] = $col;
        return $col;
    }

    private function updateColumn(string $slug, array $data): array
    {
        $out = sheetsUpdateColumn($this->cols[$slug]['id'], $data + ['expected_version' => $this->v()], 1, $this->db);
        $this->cols[$out['column']['slug']] = $out['column'];
        return $out;
    }

    private function id(string $slug): int
    {
        return $this->cols[$slug]['id'];
    }

    /** @param array<string,mixed> $cells slug => value */
    private function row(array $cells = []): array
    {
        return sheetsCreateRow($this->tid, ['cells' => $cells], 1, $this->db);
    }

    private function cell(int $rowId, string $slug): string
    {
        return sheetsRequireRow($rowId, $this->db)['cells'][$this->id($slug)];
    }

    /**
     * Compile $src as a (virtual) new column of type $type and evaluate it over $cells (slug => stored value).
     *
     * @return array{value:string,error:?string}
     */
    private function ev(string $src, array $cells = [], string $type = 'number'): array
    {
        $columns = sheetsListColumns($this->tid, $this->db);
        $compiled = sheetsFormulaCompile($src, $columns, ['id' => null, 'name' => 'Result', 'col_type' => $type]);
        $self = ['id' => 999999, 'name' => 'Result', 'slug' => 'result', 'col_type' => $type, 'formula' => $compiled['formula'], 'options' => []];
        $byId = array_column($columns, null, 'id') + [999999 => $self];
        $byIdCells = [];
        foreach ($cells as $slug => $value) {
            $byIdCells[$this->id($slug)] = $value;
        }
        return sheetsFormulaEvaluateRow([999999 => sheetsFormulaParseStored($compiled['formula'], $columns)], $byId, $byIdCells)[999999];
    }

    private function val(string $src, array $cells = [], string $type = 'number'): string
    {
        $r = $this->ev($src, $cells, $type);
        $this->assertNull($r['error'], "$src: " . $r['error']);
        return $r['value'];
    }

    private function err(string $src, array $cells = [], string $type = 'number'): string
    {
        $r = $this->ev($src, $cells, $type);
        $this->assertSame('', $r['value'], "$src stores empty on error");
        $this->assertNotNull($r['error'], "$src should error");
        return $r['error'];
    }

    /** Save-time message for $src (as a new number column unless $type). */
    private function saveError(string $src, string $type = 'number', string $name = 'Result'): string
    {
        try {
            sheetsFormulaCompile($src, sheetsListColumns($this->tid, $this->db), ['id' => null, 'name' => $name, 'col_type' => $type]);
        } catch (\SheetsFormulaException $e) {
            $this->assertSame('validation.invalid_formula', $e->errorCode);
            $this->assertSame(400, $e->status);
            return $e->getMessage();
        }
        $this->fail("expected $src to be rejected");
    }

    private function domainError(callable $fn): \SheetsDomainException
    {
        try {
            $fn();
        } catch (\SheetsDomainException $e) {
            return $e;
        }
        $this->fail('expected a domain exception');
    }

    // ------------------------------------------------------------ the three hint patterns

    public function testMathJoinAndCheck(): void
    {
        $this->assertSame('10', $this->val('= [Price] * [Qty]', ['price' => '2.5', 'qty' => '4']));
        $this->assertSame('Ada Lovelace', $this->val('= [First] & " " & [Last]', ['first' => 'Ada', 'last' => 'Lovelace'], 'text'));
        $check = '= IF([Spent] > [Budget], "Over", "OK")';
        $this->assertSame('Over', $this->val($check, ['spent' => '120', 'budget' => '100'], 'text'));
        $this->assertSame('OK', $this->val($check, ['spent' => '80', 'budget' => '100'], 'text'));
    }

    public function testStoredFormIsIdKeyedAndCanonical(): void
    {
        $p = $this->id('price');
        $q = $this->id('qty');
        $columns = sheetsListColumns($this->tid, $this->db);
        $c = sheetsFormulaCompile('=[price]×[QTY]÷2−1', $columns, ['id' => null, 'name' => 'T', 'col_type' => 'number']);
        $this->assertSame("= [#$p] * [#$q] / 2 - 1", $c['formula']);
        $this->assertSame('= [Price] * [Qty] / 2 - 1', $c['display']);
        $this->assertSame([$p, $q], $c['references']);
        // The stored form is accepted back unchanged; names with ] are written ]].
        $this->assertSame($c['formula'], sheetsFormulaCompile($c['formula'], $columns, ['id' => null, 'name' => 'T', 'col_type' => 'number'])['formula']);
        $odd = sheetsFormulaCompile('= [Odd]]Name] + (1) & "say ""hi""" & true', $columns, ['id' => null, 'name' => 'T', 'col_type' => 'text']);
        $this->assertSame('= [#' . $this->id('odd') . '] + (1) & "say ""hi""" & TRUE', $odd['formula']);
        $this->assertSame('= [Odd]]Name] + (1) & "say ""hi""" & TRUE', $odd['display']);
        $this->assertSame('5say "hi"TRUE', $this->val('= [Odd]]Name] + (1) & "say ""hi""" & true', ['odd' => '4'], 'text'));
        $this->assertSame('= 1 <> 2', sheetsFormulaCompile('=1 != 2', $columns, ['id' => null, 'name' => 'T', 'col_type' => 'checkbox'])['formula']);
        $this->assertSame('= 1 <> 2 + -3', sheetsFormulaCompile("=\t1 ≠ 2\n+ -3", $columns, ['id' => null, 'name' => 'T', 'col_type' => 'checkbox'])['formula']);
        $this->assertSame('= SUM(1, 2) <= MAX(3)', sheetsFormulaCompile('=sum(1,2)≤max (3)', $columns, ['id' => null, 'name' => 'T', 'col_type' => 'checkbox'])['formula']);
        $this->assertSame('= 2 >= 1', sheetsFormulaCompile('=2≥1', $columns, ['id' => null, 'name' => 'T', 'col_type' => 'checkbox'])['formula']);

        $this->assertSame('= [Price] * 2 + [#424242]', sheetsFormulaDisplay("= [#$p] * 2 + [#424242]", $columns), 'deleted columns stay as ids');
        $this->assertNull(sheetsFormulaDisplay('=$Amount*2', $columns), 'pre-P2-2 opaque text does not parse');
    }

    public function testOperatorsPrecedenceAndUnary(): void
    {
        $this->assertSame('7', $this->val('= 1 + 2 * 3'));
        $this->assertSame('9', $this->val('= (1 + 2) * 3'));
        $this->assertSame('6', $this->val('= -2 * -3'));
        $this->assertSame('2', $this->val('= 6 × 2 ÷ 4 − 1'));
        $this->assertSame('15', $this->val('= 1 & 2 + 3', [], 'text'), '& binds looser than +');
        $this->assertSame('1', $this->val('= 1 + 1 = 2', [], 'checkbox'), 'comparison is lowest');
        $this->assertSame('0.3', $this->val('= 0.1 + 0.2'));
        $this->assertSame('1', $this->val('= 0.1 + 0.2 = 0.3', [], 'checkbox'));
        $this->assertSame('0.33333333333333', $this->val('= 1 / 3'));
        $this->assertSame('0', $this->val('= -0'));
        $this->assertSame('2', $this->val('= TRUE + [Done] + [Paid]', ['done' => '1']), 'TRUE = 1, FALSE = 0 in arithmetic');
        $this->assertSame('-1', $this->val('= -TRUE'));
    }

    public function testEmptyNumbersAndAggregateFunctions(): void
    {
        $this->assertSame('1', $this->val('= [Price] + 1'), 'empty Number is 0 in + - * /');
        $this->assertSame('-0.5', $this->val('= -[Price] - 0.5'));
        $this->assertSame('5', $this->val('= SUM([Price], [Qty], 2)', ['qty' => '3']));
        $this->assertSame('0', $this->val('= SUM([Price])'));
        $this->assertSame('3', $this->val('= AVERAGE([Price], [Qty], 2)', ['qty' => '4']), 'empties ignored');
        $this->assertSame('', $this->val('= AVERAGE([Price])'), 'all empty => empty');
        $this->assertSame('2', $this->val('= MIN([Price], [Qty], 2)', ['qty' => '4']));
        $this->assertSame('4', $this->val('= MAX([Price], [Qty], 2, TRUE)', ['qty' => '4']));
        $this->assertSame('', $this->val('= MAX([Price])'));
        $this->assertSame('4', $this->val('= COUNT([Price], [Qty], [Name], [Done], [Paid], [Close], 0, "")', ['qty' => '0', 'name' => 'x', 'done' => '1', 'paid' => '0']));
        $this->assertSame('0', $this->val('= COUNT([Price], [Close], [Name])'));
        $this->assertSame('Not a number: [Name]', $this->err('= SUM([Name])', ['name' => 'x']));
        $this->assertSame('Not a number: 2026-01-02', $this->err('= SUM([Close])', ['close' => '2026-01-02']));
        $this->assertSame('Not a number: 2026-01-02', $this->err('= AVERAGE(1, [Close])', ['close' => '2026-01-02']));
        $this->assertSame('MIN can\'t mix numbers and dates', $this->err('= MIN(1, [Close])', ['close' => '2026-01-02']));
        $this->assertSame('MAX can\'t mix numbers and dates', $this->err('= MAX([Close], 1)', ['close' => '2026-01-02']));
        $this->assertSame('Not a number: "a"', $this->err('= MIN("a")'));
    }

    public function testDates(): void
    {
        $d = ['close' => '2026-03-01', 'start' => '2026-02-01'];
        $this->assertSame('2026-03-08', $this->val('= [Close] + 7', $d, 'date'));
        $this->assertSame('2026-03-08', $this->val('= 7 + [Close]', $d, 'date'));
        $this->assertSame('2026-02-28', $this->val('= [Close] - 1.5', $d, 'date'), 'whole days (floored)');
        $this->assertSame('28', $this->val('= [Close] - [Start]', $d));
        $this->assertSame('', $this->val('= [Close] - [Start]', ['close' => '2026-03-01']), 'empty date => empty');
        $this->assertSame('', $this->val('= [Close] + 1', [], 'date'));
        $this->assertSame('', $this->val('= 1 + [Close]', [], 'date'));
        $this->assertSame('2026-03-01', $this->val('= MAX([Close], [Start])', $d, 'date'));
        $this->assertSame('2026-02-01', $this->val('= MIN([Close], [Start])', $d, 'date'));
        $this->assertSame('', $this->val('= MIN([Close], [Start])', [], 'date'));
        $this->assertSame('2026-12-25', $this->val('= "2026-12-25"', [], 'date'), 'ISO text stores into a date column');
        $this->assertSame('1', $this->val('= [Close] > "2026-01-01"', $d, 'checkbox'), 'ISO literal is read as a date');
        $this->assertSame('1', $this->val('= "2026-01-01" < [Close]', $d, 'checkbox'));
        $this->assertSame('0', $this->val('= [Close] > [Start]', ['close' => '2026-03-01'], 'checkbox'), 'ordering with an empty date is FALSE');
        $this->assertSame('1', $this->val('= [Close] = [Start]', [], 'checkbox'), 'empty equals only empty');
        $this->assertSame('1', $this->val('= [Close] <> [Start]', ['close' => '2026-03-01'], 'checkbox'));
        $this->assertSame('0', $this->val('= [Close] = [Start]', ['close' => '2026-03-01'], 'checkbox'));
        $this->assertSame('1', $this->val('= [Close] >= [Start]', $d, 'checkbox'));
        $this->assertSame('2026-03-01|28', $this->val('= [Close] & "|" & ([Close] - [Start])', $d, 'text'));
        $this->assertSame("Can't add two dates", $this->err('= [Close] + [Start]', $d, 'date'));
        $this->assertSame("Can't subtract a date from a number", $this->err('= 1 - [Close]', $d, 'date'));
        $this->assertSame("Result isn't a date", $this->err('= [Close] + 99999999', $d, 'date'));
        $this->assertSame("Result isn't a date", $this->err('= "soon"', [], 'date'));
        $this->assertSame("Result isn't a date", $this->err('= 5', [], 'date'));
        $this->assertSame('Not a number: [Close]', $this->err('= [Close] * 2', $d));
    }

    public function testComparisonsAndLogic(): void
    {
        $this->assertSame('1', $this->val('= [Name] = "ACME"', ['name' => 'acme'], 'checkbox'), 'text compares case-insensitively');
        $this->assertSame('1', $this->val('= [First] < [Last]', ['first' => 'apple', 'last' => 'Banana'], 'checkbox'));
        $this->assertSame('1', $this->val('= [Stage] = "won"', ['stage' => 'Won'], 'checkbox'), 'select reads as its label');
        $this->assertSame('1', $this->val('= [Price] = 0', [], 'checkbox'), 'empty number compares as 0');
        $this->assertSame('1', $this->val('= [Done] = FALSE', [], 'checkbox'), 'empty checkbox is FALSE');
        $this->assertSame('1', $this->val('= [Done] > [Paid]', ['done' => '1'], 'checkbox'));
        $this->assertSame('0', $this->val('= 3 < 2', [], 'checkbox'));
        $this->assertSame('1', $this->val('= 2 <= 2', [], 'checkbox'));
        $this->assertSame('1', $this->val('= AND([Done], [Price] > 1, TRUE)', ['done' => '1', 'price' => '5'], 'checkbox'));
        $this->assertSame('0', $this->val('= AND([Done], [Paid])', ['done' => '1'], 'checkbox'));
        $this->assertSame('1', $this->val('= OR([Done], [Paid])', ['paid' => '1'], 'checkbox'));
        $this->assertSame('0', $this->val('= OR(FALSE, [Paid])', [], 'checkbox'));
        $this->assertSame('1', $this->val('= [Done] = TRUE', ['done' => '1']), 'a boolean stores 1/0 in a number column');
        $this->assertSame('AND needs TRUE or FALSE values', $this->err('= AND([Done], 1)', [], 'checkbox'));
        $this->assertSame('OR needs TRUE or FALSE values', $this->err('= OR("x")', [], 'checkbox'));
        $this->assertSame("Can't compare Text with Number", $this->err('= IF([Done], 1, "x") = 1', [], 'checkbox'), 'runtime mismatch when not knowable at save');
        $this->assertSame("Can't compare Text with Date", $this->err('= IF([Done], [Close], "x") = [Close]', ['close' => '2026-01-01'], 'checkbox'));
        $this->assertSame("Result isn't TRUE or FALSE", $this->err('= 1', [], 'checkbox'));
        $this->assertSame('', $this->val('= IF([Done], TRUE)', [], 'checkbox'), 'IF default "" stores empty');
    }

    public function testIfRoundConcatAndResultTypes(): void
    {
        $this->assertSame('', $this->val('= IF([Done], 5)'), 'IF without else is "" => empty number');
        $this->assertSame('5', $this->val('= IF([Done], 5)', ['done' => '1']));
        $this->assertSame('0', $this->val('= IF([Qty] = 0, 0, [Price] / [Qty])'), 'only the chosen branch is evaluated');
        $this->assertSame('IF needs TRUE or FALSE', $this->err('= IF(1, 2, 3)'));
        $this->assertSame('2.68', $this->val('= ROUND(2.675, 2)'), 'decimal half away from zero');
        $this->assertSame('-3', $this->val('= ROUND(-2.5)'));
        $this->assertSame('2', $this->val('= ROUND(1.5, 0)'));
        $this->assertSame('10', $this->val('= ROUND(9.995, 2)'));
        $this->assertSame('100', $this->val('= ROUND(99.5)'));
        $this->assertSame('1.25', $this->val('= ROUND(1.25, 10)'));
        $this->assertSame('1', $this->val('= ROUND(TRUE)'));
        $this->assertSame('', $this->val('= ROUND([Price], 2)'), 'ROUND of empty stays empty');
        foreach (['= ROUND(1, 11)', '= ROUND(1, -1)', '= ROUND(1, 1.5)'] as $bad) {
            $this->assertSame('ROUND digits must be a whole number from 0 to 10', $this->err($bad));
        }
        $this->assertSame('12.5-2026-01-02-TRUE-FALSE-', $this->val('= CONCAT([Price], "-", [Close], "-", [Done], "-", [Paid], "-", [Qty])',
            ['price' => '12.50', 'close' => '2026-01-02', 'done' => '1'], 'text'));
        $this->assertSame('', $this->val('= [Name]', [], 'number'), 'empty text => empty number');
        $this->assertSame("Result isn't a number", $this->err('= "x"'));
        $this->assertSame("Result isn't a number", $this->err('= [Close]', ['close' => '2026-01-01']));
        $this->assertSame('42', $this->val('= 42', [], 'text'));
        $this->assertSame('Number is too large', $this->err('= 1' . str_repeat('0', 40) . ' * 1' . str_repeat('0', 40)));
        $this->assertSame('Number is too large', $this->err('= 1' . str_repeat('0', 200) . ' * 1' . str_repeat('0', 200), [], 'text'));
        $this->assertSame('Result is too long', $this->err('= [Name] & [Name]', ['name' => str_repeat('x', 6000)], 'text'));
        try {
            sheetsFormulaStore(['t' => 'n', 'v' => 1.0], ['col_type' => 'single_select']);
            $this->fail('select results are never stored');
        } catch (\SheetsFormulaCellError $e) {
            $this->assertSame("Formula columns can't be Select columns.", $e->getMessage());
        }
    }

    public function testPerCellErrorsStoreEmpty(): void
    {
        $this->assertSame('Division by zero', $this->err('= [Price] / [Qty]', ['price' => '4']));
        $this->assertSame('Not a number: [Name]', $this->err('= [Name] * 2', ['name' => 'abc']));
        $this->assertSame('Not a number: "abc"', $this->err('= "abc" + 1'));
        $this->assertSame('Not a number: x', $this->err('= -("x" & "")'));
        $this->assertSame('0', $this->val('= [Price] * 2', ['price' => '#ERR']), 'a non-numeric stored value reads as empty (0)');
    }

    // ------------------------------------------------------------ save-time errors

    public static function saveErrors(): array
    {
        return [
            'A1 cell' => ['= C7 * 2', self::A1],
            'A1 range' => ['= SUM(A1:B3)', self::A1],
            'A1 absolute' => ['= $B$2', self::A1],
            'A1 column range' => ['= SUM(A:A)', self::A1],
            'unknown column' => ['= [Price] * [Qty2]', 'Unknown column [Qty2]'],
            'unknown function' => ['= VLOOKUP([Price], 1)', 'VLOOKUP' . self::FN],
            'unknown function lower-case' => ['= today()', 'TODAY' . self::FN],
            'rand' => ['= RAND ()', 'RAND' . self::FN],
            'too long' => ['= ' . str_repeat('1+', 999) . '1', 'Formulas are limited to 2,000 characters.'],
            'missing paren' => ['= SUM([Price], [Qty]', 'Missing ) at character 21'],
            'missing paren in group' => ['= (1 + 2 * 3', 'Missing ) at character 13'],
            'unexpected comma' => ['= 1 + , 2', 'Unexpected "," at character 7'],
            'unexpected end' => ['= 1 +', 'Unexpected end of formula at character 6'],
            'nothing after =' => ['=', 'Unexpected end of formula at character 2'],
            'non-associative compare' => ['= 1 < 2 < 3', 'Unexpected "<" at character 9'],
            'trailing token' => ['= 1 2', 'Unexpected "2" at character 5'],
            'no prefix' => ['[Price] * 2', 'Formulas start with "=".'],
            'bare name' => ['= Price * 2', 'Unexpected "Price" at character 3'],
            'sigil name' => ['=$Amount*2', 'Unexpected "$Amount" at character 2'],
            'percent' => ['= 50%', 'Unexpected "%" at character 5'],
            'caret' => ['= 2 ^ 3', 'Unexpected "^" at character 5'],
            'trailing dot' => ['= 1.', 'Unexpected "." at character 4'],
            'leading dot' => ['= .5', 'Unexpected "." at character 3'],
            'unterminated ref' => ['= [Price', 'Missing ] at character 9'],
            'unterminated text' => ['= "abc', 'Missing " at character 7'],
            'round arity' => ['= ROUND()', 'ROUND takes 1 or 2 arguments.'],
            'if arity' => ['= IF(TRUE)', 'IF takes 2 or 3 arguments.'],
            'sum arity' => ['= SUM()', 'SUM needs at least one argument.'],
            'empty ref' => ['= []', 'Unknown column []'],
            'unknown id' => ['= [#987654]', 'Unknown column [#987654]'],
            'static text vs number' => ['= [Name] > 5', "Can't compare Text with Number"],
            'static date vs text column' => ['= [Close] = [Name]', "Can't compare Date with Text"],
            'static date vs non-ISO literal' => ['= "soon" < [Close]', "Can't compare Text with Date"],
            'static checkbox vs number' => ['= [Done] = 1', "Can't compare Checkbox with Number"],
            'static nested' => ['= IF(COUNT([Price]) = "x", 1, 2)', "Can't compare Number with Text"],
            'invalid utf-8' => ["= \"\xff\"", 'Formulas must be UTF-8 text.'],
        ];
    }

    #[DataProvider('saveErrors')]
    public function testSaveTimeErrorsUseTheExactMessage(string $src, string $message): void
    {
        $this->assertSame($message, $this->saveError($src));
    }

    public function testSaveTimeTypeErrorsNotKnowableAreAllowed(): void
    {
        $cols = sheetsListColumns($this->tid, $this->db);
        foreach (['= IF([Done], 1, "x") = 1', '= MIN([Close], [Start]) > "2026-01-01"', '= [Close] - [Start] > 3', '= ([Close] + 1) = [Start]', '= -[Price] < 0'] as $src) {
            $this->assertStringStartsWith('= ', sheetsFormulaCompile($src, $cols, ['id' => null, 'name' => 'T', 'col_type' => 'checkbox'])['formula'], $src);
        }
        $this->assertSame('formula must be a string.', $this->domainError(fn () => sheetsFormulaCompile(['=1'], $cols, ['id' => null, 'name' => 'T', 'col_type' => 'number']))->getMessage());
        $this->assertSame("Formula columns can't be Select columns.", $this->saveError('= "Won"', 'single_select'));
    }

    // ------------------------------------------------------------ columns: create / update / cycles / select

    public function testCreateFormulaColumnEvaluatesExistingRowsAndRecomputesOnRowSave(): void
    {
        $r1 = $this->row(['price' => '2.5', 'qty' => '4']);
        $r2 = $this->row(['price' => '3']);
        $out = sheetsCreateColumn($this->tid, ['name' => 'Total', 'col_type' => 'number', 'formula' => '= [Price] * [Qty]', 'expected_version' => $this->v()], 1, $this->db);
        $this->cols['total'] = $out['column'];
        $this->assertSame(2, $out['backfilled_rows']);
        $this->assertSame('= [#' . $this->id('price') . '] * [#' . $this->id('qty') . ']', $out['column']['formula']);
        $this->assertSame(['10', '0'], [$this->cell($r1['id'], 'total'), $this->cell($r2['id'], 'total')]);

        // Recompute on source cell save; the row version bumps once.
        $saved = sheetsUpdateRow($r2['id'], ['expected_version' => 1, 'cells' => ['qty' => '5']], 1, $this->db);
        $this->assertSame([2, '15'], [$saved['version'], $saved['cells'][$this->id('total')]]);
        // New rows are evaluated too.
        $this->assertSame('6', $this->row(['price' => '3', 'qty' => '2'])['cells'][$this->id('total')]);
    }

    public function testFormulaOnFormulaAndRecomputeTriggers(): void
    {
        $r = $this->row(['name' => 'Desk', 'price' => '100', 'qty' => '2']);
        $this->addColumn(['name' => 'Total', 'col_type' => 'number', 'formula' => '= [Price] * [Qty]']);
        $this->addColumn(['name' => 'Taxed', 'col_type' => 'number', 'formula' => '= ROUND([Total] * 1.075, 2)']);
        $this->addColumn(['name' => 'Label', 'col_type' => 'text', 'formula' => '= [Name] & ": " & [Taxed]']);
        $this->assertSame(['200', '215', 'Desk: 215'], [$this->cell($r['id'], 'total'), $this->cell($r['id'], 'taxed'), $this->cell($r['id'], 'label')]);

        // Changing an upstream formula recomputes every row and every dependant (dependency order, not column order).
        $out = $this->updateColumn('total', ['formula' => '= [Price] * [Qty] + 10']);
        $this->assertSame(['formula'], $out['changed']);
        $this->assertSame(['210', 'Desk: 225.75'], [$this->cell($r['id'], 'total'), $this->cell($r['id'], 'label')]);
        $this->assertSame(1, sheetsSearch('225.75', [], $this->db)['total_rows'], 'FTS sees computed values');

        // Renaming a referenced column changes nothing (id-keyed) and recomputes nothing.
        $before = sheetsRequireRow($r['id'], $this->db);
        $this->updateColumn('price', ['name' => 'Unit price']);
        $this->assertSame($before, sheetsRequireRow($r['id'], $this->db));
        $this->assertSame('= [Unit price] * [Qty] + 10', sheetsFormulaDisplay($this->cols['total']['formula'], sheetsListColumns($this->tid, $this->db)));
        $this->assertSame('200', sheetsUpdateRow($r['id'], ['expected_version' => 1, 'cells' => ['qty' => '1.9']], 1, $this->db)['cells'][$this->id('total')]);

        // A referenced column changing type recomputes (text in arithmetic => empty; downstream reads empty as 0).
        $this->updateColumn('qty', ['col_type' => 'text']);
        $this->assertSame(['', '0', 'Desk: 0'], [$this->cell($r['id'], 'total'), $this->cell($r['id'], 'taxed'), $this->cell($r['id'], 'label')]);
        $this->updateColumn('qty', ['col_type' => 'number']);
        $this->assertSame('200', $this->cell($r['id'], 'total'));

        // Changing a formula column's result type recomputes instead of re-validating (no 409).
        $this->updateColumn('taxed', ['col_type' => 'checkbox']);
        $this->assertSame('', $this->cell($r['id'], 'taxed'), "Result isn't TRUE or FALSE");
        $this->updateColumn('taxed', ['col_type' => 'text', 'formula' => '= "T" & [Total]']);
        $this->assertSame(['T200', 'Desk: T200'], [$this->cell($r['id'], 'taxed'), $this->cell($r['id'], 'label')]);

        // Deleting a referenced column: dependants store empty ("[#id] was deleted").
        sheetsDeleteColumn($this->id('qty'), ['expected_version' => $this->v()], 1, $this->db);
        $this->assertSame(['', 'T', 'Desk: T'], [$this->cell($r['id'], 'total'), $this->cell($r['id'], 'taxed'), $this->cell($r['id'], 'label')]);
        $cols = array_column(sheetsListColumns($this->tid, $this->db), null, 'id');
        $res = sheetsFormulaEvaluateRow(sheetsFormulaPlans(array_values($cols)), $cols, sheetsRequireRow($r['id'], $this->db)['cells']);
        $this->assertSame('[#' . $this->id('qty') . '] was deleted', $res[$this->id('total')]['error']);
    }

    public function testRemoveFormulaKeepsValuesAndMakesCellsWritable(): void
    {
        $r = $this->row(['price' => '4', 'qty' => '3']);
        $this->addColumn(['name' => 'Total', 'col_type' => 'number', 'formula' => '= [Price] * [Qty]']);
        $this->assertSame('12', $this->cell($r['id'], 'total'));
        $out = $this->updateColumn('total', ['formula' => null]);
        $this->assertNull($out['column']['formula']);
        $this->assertSame('number', $out['column']['col_type']);
        $this->assertSame('12', $this->cell($r['id'], 'total'), 'current values are kept');
        $this->assertSame('99', sheetsUpdateRow($r['id'], ['expected_version' => 1, 'cells' => ['total' => '99', 'qty' => '1']], 1, $this->db)['cells'][$this->id('total')]);
        $this->assertNull($this->updateColumn('total', ['formula' => ' '])['column']['formula'], 'blank formula = none');
        // Removing a formula while retyping re-validates the kept values like any plain column.
        $this->addColumn(['name' => 'Flag', 'col_type' => 'text', 'formula' => '= "yes"']);
        $this->assertSame('column.incompatible_values', $this->domainError(fn () => $this->updateColumn('flag', ['formula' => null, 'col_type' => 'number']))->errorCode);
    }

    public function testWritesToFormulaCellsAre422(): void
    {
        $r = $this->row(['price' => '4']);
        $this->addColumn(['name' => 'Total', 'col_type' => 'number', 'formula' => '= [Price] * 2']);
        foreach ([
            fn () => sheetsUpdateRow($r['id'], ['expected_version' => 1, 'cells' => ['total' => '5']], 1, $this->db),
            fn () => sheetsUpdateRow($r['id'], ['expected_version' => 1, 'cells' => [(string)$this->id('total') => '']], 1, $this->db),
            fn () => $this->row(['price' => '1', 'total' => '2']),
        ] as $write) {
            $e = $this->domainError($write);
            $this->assertInstanceOf(\SheetsValidationException::class, $e);
            $this->assertSame(['formula.read_only', 422], [$e->errorCode, $e->status]);
            $this->assertSame('"Total" is a formula column; its cells are computed and read-only.', $e->getMessage());
        }
        $this->assertSame([1, '8'], [sheetsRequireRow($r['id'], $this->db)['version'], $this->cell($r['id'], 'total')], 'nothing was written');
    }

    public function testCyclesAndSelfReferenceAreRejectedAtSave(): void
    {
        $this->addColumn(['name' => 'Total', 'col_type' => 'number', 'formula' => '= [Price] * [Qty]']);
        $cycle = fn (string $slug, string $f): string => $this->domainError(fn () => $this->updateColumn($slug, ['formula' => $f]))->getMessage();
        $this->assertSame('Price uses Total, which uses Price.', $cycle('price', '= [Total] / 2'));
        $this->assertSame('Total uses Total.', $cycle('total', '= [Total] + 1'));
        $this->assertSame('Total uses Total.', $cycle('total', '= [#' . $this->id('total') . '] + 1'));
        $this->addColumn(['name' => 'Net', 'col_type' => 'number', 'formula' => '= [Total] - 1']);
        $this->assertSame('Qty uses Net, which uses Total, which uses Qty.', $cycle('qty', '= [Net] * 2'));
        $this->assertSame('X uses X.', $this->domainError(fn () => $this->addColumn(['name' => 'X', 'formula' => '= [x] + 1']))->getMessage());
        // Renaming in the same save: the new name refers to the column itself.
        $this->assertSame('Gross uses Gross.', $this->domainError(fn () => $this->updateColumn('net', ['name' => 'Gross', 'formula' => '= [Gross] * 2']))->getMessage());
        // A non-cyclic chain through the same column is fine.
        $this->assertSame('= [#' . $this->id('price') . '] * 2', $this->updateColumn('qty', ['formula' => '= [Price] * 2'])['column']['formula']);
    }

    public function testSelectColumnsCannotCarryFormulas(): void
    {
        $e = $this->domainError(fn () => $this->addColumn(['name' => 'S', 'col_type' => 'single_select', 'options' => [['label' => 'A', 'slot' => 1]], 'formula' => '= "A"']));
        $this->assertSame(["Formula columns can't be Select columns.", 'validation.invalid_formula'], [$e->getMessage(), $e->errorCode]);
        $this->addColumn(['name' => 'Total', 'col_type' => 'number', 'formula' => '= 1']);
        $e = $this->domainError(fn () => $this->updateColumn('total', ['col_type' => 'single_select', 'options' => [['label' => '1', 'slot' => 1]]]));
        $this->assertSame("Formula columns can't be Select columns.", $e->getMessage());
        $this->assertSame("Formula columns can't be Select columns.", $this->domainError(fn () => $this->updateColumn('stage', ['formula' => '= "Won"']))->getMessage());
        // Removing the formula in the same save allows the switch.
        $this->assertSame('single_select', $this->updateColumn('total', ['formula' => null, 'col_type' => 'single_select', 'options' => [['label' => '1', 'slot' => 1]]])['column']['col_type']);
    }

    public function testLegacyOpaqueFormulasAreLeftAlone(): void
    {
        $r = $this->row(['price' => '4']);
        $this->addColumn(['name' => 'Old', 'col_type' => 'text']);
        $this->db->prepare("UPDATE sheet_columns SET formula = '=\$Amount*2' WHERE id = :id")->execute([':id' => $this->id('old')]);
        $this->db->prepare("UPDATE sheet_cells SET value_text = 'kept' WHERE column_id = :id")->execute([':id' => $this->id('old')]);
        $this->assertSame('5', sheetsUpdateRow($r['id'], ['expected_version' => 1, 'cells' => ['price' => '5']], 1, $this->db)['cells'][$this->id('price')]);
        $this->assertSame('kept', $this->cell($r['id'], 'old'), 'unparseable stored formula: cell not rewritten');
        $this->assertSame([], sheetsFormulaRecompute($this->tid, null, $this->db));
        $this->assertSame('formula.read_only', $this->domainError(fn () => $this->row(['old' => 'x']))->errorCode);
    }

    public function testRuntimeCycleInStoredDataStoresEmpty(): void
    {
        $r = $this->row();
        $this->addColumn(['name' => 'A', 'col_type' => 'number', 'formula' => '= 1']);
        $this->addColumn(['name' => 'B', 'col_type' => 'number', 'formula' => '= [A] + 1']);
        // Only reachable through direct DB edits (save rejects cycles).
        $this->db->prepare('UPDATE sheet_columns SET formula = :f WHERE id = :id')->execute([':f' => '= [#' . $this->id('b') . '] + 1', ':id' => $this->id('a')]);
        sheetsFormulaRecompute($this->tid, null, $this->db);
        $this->assertSame(['1', ''], [$this->cell($r['id'], 'a'), $this->cell($r['id'], 'b')], 'the column that closes the loop errors');
        $cols = array_column(sheetsListColumns($this->tid, $this->db), null, 'id');
        $res = sheetsFormulaEvaluateRow(sheetsFormulaPlans(array_values($cols)), $cols, []);
        $this->assertSame('Circular reference', $res[$this->id('b')]['error']);
    }

    public function testValidateFormulaDryRun(): void
    {
        $this->addColumn(['name' => 'Total', 'col_type' => 'number', 'formula' => '= [Price] * [Qty]']);
        $before = $this->v();
        $ok = sheetsValidateFormula($this->tid, ['formula' => '= [price] * 2'], $this->db);
        $this->assertSame(['valid' => true, 'formula' => '= [#' . $this->id('price') . '] * 2', 'display' => '= [Price] * 2', 'references' => [$this->id('price')]], $ok);
        $bad = sheetsValidateFormula($this->tid, ['formula' => '= C7'], $this->db);
        $this->assertSame(['valid' => false, 'error' => ['code' => 'validation.invalid_formula', 'message' => self::A1, 'reason' => 'a1_reference']], $bad);
        $this->assertSame('Price uses Total, which uses Price.', sheetsValidateFormula($this->tid, ['formula' => '= [Total]', 'column_id' => $this->id('price')], $this->db)['error']['message']);
        $this->assertSame('New uses New.', sheetsValidateFormula($this->tid, ['formula' => '= [new]', 'name' => 'New'], $this->db)['error']['message']);
        $this->assertSame('select_result', sheetsValidateFormula($this->tid, ['formula' => '= 1', 'col_type' => 'single_select'], $this->db)['error']['reason']);
        $this->assertSame('select_result', sheetsValidateFormula($this->tid, ['formula' => '= 1', 'column_id' => $this->id('stage')], $this->db)['error']['reason']);
        $this->assertSame('type', sheetsValidateFormula($this->tid, [], $this->db)['error']['reason']);
        $this->assertSame('column.not_found', $this->domainError(fn () => sheetsValidateFormula($this->tid, ['formula' => '= 1', 'column_id' => 424242], $this->db))->errorCode);
        $this->assertSame('validation.invalid_col_type', $this->domainError(fn () => sheetsValidateFormula($this->tid, ['formula' => '= 1', 'col_type' => 'formula'], $this->db))->errorCode);
        $this->assertSame('table.not_found', $this->domainError(fn () => sheetsValidateFormula(424242, ['formula' => '= 1'], $this->db))->errorCode);
        $this->assertSame($before, $this->v(), 'dry run never writes');
    }

    // ------------------------------------------------------------ options_json (B3) and footer (§6.7)

    public function testOptionsJsonAcceptsTheOldListAndTheObjectForm(): void
    {
        $sid = $this->id('stage');
        $this->assertSame('[{"label":"Lead","slot":1},{"label":"Won","slot":4}]', $this->db->query("SELECT options_json FROM sheet_columns WHERE id = $sid")->fetchColumn(), 'no footer: the bare list is stored');
        $this->assertSame([['label' => 'Lead', 'slot' => 1], ['label' => 'Won', 'slot' => 4]], $this->cols['stage']['options']);
        $this->assertNull($this->cols['stage']['footer']);

        $out = $this->updateColumn('stage', ['footer' => 'Count']);
        $this->assertSame(['footer'], $out['changed']);
        $this->assertSame([['label' => 'Lead', 'slot' => 1], ['label' => 'Won', 'slot' => 4]], $out['column']['options'], 'options stays the bare list');
        $this->assertSame('count', $out['column']['footer']);
        $this->assertSame('{"options":[{"label":"Lead","slot":1},{"label":"Won","slot":4}],"footer":"count"}', $this->db->query("SELECT options_json FROM sheet_columns WHERE id = $sid")->fetchColumn());
        // Cell validation (array_column over options) keeps working on the object form.
        $this->assertSame('Won', $this->row(['stage' => 'Won'])['cells'][$sid]);
        $this->assertSame('validation.invalid_cell', $this->domainError(fn () => $this->row(['stage' => 'Lost']))->errorCode);
        // The object form is accepted as input too.
        $this->assertSame([['label' => 'A', 'slot' => 2]], sheetsNormalizeOptions('single_select', '{"options":[{"label":"A","slot":2}],"footer":"count"}'));

        $this->assertSame(['options' => [], 'footer' => null], sheetsDecodeColumnOptions('not json'));
        $this->assertSame(['options' => [], 'footer' => null], sheetsDecodeColumnOptions('{"options":"x","footer":"median"}'));
        $this->assertSame(['options' => [['label' => 'Z', 'slot' => 1]], 'footer' => null], sheetsDecodeColumnOptions('[{"label":"Z","slot":1}]'));
        $this->assertSame('[]', sheetsEncodeColumnOptions([], null));
        $this->assertSame('{"options":[],"footer":"sum"}', sheetsEncodeColumnOptions([], 'sum'));
    }

    public function testFooterChoiceIsAStructuralWritePerType(): void
    {
        $v = $this->v();
        $revs = count(sheetsListRevisions($this->wbId, 200, 0, $this->db));
        $out = $this->updateColumn('price', ['footer' => 'sum']);
        $this->assertSame([$v + 1, 'sum'], [$out['workbook']['version'], $out['column']['footer']]);
        $this->assertSame($revs + 1, count(sheetsListRevisions($this->wbId, 200, 0, $this->db)), 'a revision is cut');
        $this->assertSame('workbook.version_conflict', $this->domainError(fn () => sheetsUpdateColumn($this->id('price'), ['footer' => 'max', 'expected_version' => $v], 1, $this->db))->errorCode);
        $this->assertSame('validation.missing_expected_version', $this->domainError(fn () => sheetsUpdateColumn($this->id('price'), ['footer' => 'max'], 1, $this->db))->errorCode);

        $valid = ['number' => ['sum', 'count', 'average', 'min', 'max'], 'date' => ['count', 'min', 'max'], 'text' => ['count'], 'single_select' => ['count'], 'checkbox' => ['count']];
        foreach ($valid as $type => $ok) {
            foreach (['sum', 'count', 'average', 'min', 'max'] as $agg) {
                if (in_array($agg, $ok, true)) {
                    $this->assertSame($agg, sheetsNormalizeFooter($type, strtoupper($agg)));
                } else {
                    $this->assertSame('validation.invalid_footer', $this->domainError(fn () => sheetsNormalizeFooter($type, $agg))->errorCode, "$type/$agg");
                }
            }
        }
        foreach ([null, '', 'none', ' None '] as $none) {
            $this->assertNull(sheetsNormalizeFooter('number', $none));
        }
        $this->assertSame('validation.invalid_footer', $this->domainError(fn () => sheetsNormalizeFooter('number', ['sum']))->errorCode);
        $this->assertSame('validation.invalid_footer', $this->domainError(fn () => $this->addColumn(['name' => 'Notes', 'footer' => 'sum']))->errorCode);
        $this->assertSame('count', $this->addColumn(['name' => 'Tags', 'footer' => 'count'])['footer']);
        $this->assertSame('sum', $this->addColumn(['name' => 'Total', 'col_type' => 'number', 'formula' => '= [Price]', 'footer' => 'sum'])['footer'], 'number formula columns take every aggregate');

        // A type change drops a footer the new type cannot have; a valid one survives.
        $out = $this->updateColumn('price', ['col_type' => 'text']);
        $this->assertNull($out['column']['footer']);
        $this->assertContains('footer', $out['changed']);
        $this->updateColumn('close', ['footer' => 'count']);
        $this->assertSame('count', $this->updateColumn('close', ['col_type' => 'text'])['column']['footer']);
        $this->assertSame('count', $this->updateColumn('tags', ['col_type' => 'checkbox'])['column']['footer']);
        $this->assertNull($this->updateColumn('tags', ['footer' => 'none'])['column']['footer']);
    }

    public function testFooterAggregatesOverTheFilteredRows(): void
    {
        $this->addColumn(['name' => 'Total', 'col_type' => 'number', 'formula' => '= [Price] / [Qty]', 'footer' => 'sum']);
        $this->updateColumn('price', ['footer' => 'average']);
        $this->updateColumn('qty', ['footer' => 'max']);
        $this->updateColumn('spent', ['footer' => 'min']);
        $this->updateColumn('budget', ['footer' => 'count']);
        $this->updateColumn('close', ['footer' => 'min']);
        $this->updateColumn('start', ['footer' => 'max']);
        $this->updateColumn('done', ['footer' => 'count']);
        $this->updateColumn('name', ['footer' => 'count']);
        foreach ([
            ['name' => 'a', 'price' => '10', 'qty' => '2', 'close' => '2026-03-01', 'done' => '1', 'stage' => 'Won', 'budget' => '0'],
            ['name' => 'b', 'price' => '20', 'qty' => '0', 'close' => '2026-01-15', 'done' => '0', 'stage' => 'Won'],
            ['name' => '', 'price' => '5', 'qty' => '5', 'done' => '1', 'stage' => 'Lead'],
            ['name' => 'd', 'price' => '30', 'qty' => '3', 'close' => '2026-02-01', 'stage' => 'Won'],
        ] as $cells) {
            $this->row($cells);
        }
        $all = sheetsTableFooter($this->tid, [], $this->db);
        $this->assertSame([4, 4, []], [$all['matched'], $all['total'], $all['filters']]);
        $by = array_column($all['footers'], null, 'slug');
        $this->assertSame(['name', 'price', 'qty', 'spent', 'budget', 'close', 'start', 'done', 'total'], array_column($all['footers'], 'slug'));
        $this->assertSame(['column_id' => $this->id('total'), 'slug' => 'total', 'aggregate' => 'sum', 'value' => '16', 'errors' => 1], $by['total'], '5 + 1 + 10; the ÷0 row is skipped and counted');
        $this->assertSame(['16.25', '5', null, 1, '2026-01-15', null, 2, 3], [
            $by['price']['value'], $by['qty']['value'], $by['spent']['value'], $by['budget']['value'],
            $by['close']['value'], $by['start']['value'], $by['done']['value'], $by['name']['value'],
        ]);
        $this->assertNull($by['price']['errors']);

        // Footer Sum over filtered rows (the personal filter, whole matched set).
        $won = sheetsTableFooter($this->tid, ['f' => ['stage:any:Won', 'price:gt:15']], $this->db);
        $by = array_column($won['footers'], null, 'slug');
        $this->assertSame([2, 4], [$won['matched'], $won['total']]);
        $this->assertSame(['10', 1, '25', 0], [$by['total']['value'], $by['total']['errors'], $by['price']['value'], $by['done']['value']]);
        $this->assertSame([['column' => 'stage', 'op' => 'any', 'value' => ['Won']], ['column' => 'price', 'op' => 'gt', 'value' => '15']], $won['filters']);

        $none = array_column(sheetsTableFooter($this->tid, ['f' => 'name:contains:zzz'], $this->db)['footers'], null, 'slug');
        $this->assertSame(['0', null, null, 0], [$none['total']['value'], $none['price']['value'], $none['close']['value'], $none['done']['value']], 'empty set: Sum 0, others empty, Count 0');

        $this->assertSame('validation.invalid_filter', $this->domainError(fn () => sheetsTableFooter($this->tid, ['f' => 'nope:empty'], $this->db))->errorCode);
        $this->assertSame('table.not_found', $this->domainError(fn () => sheetsTableFooter(424242, [], $this->db))->errorCode);
    }

    public function testFooterWithoutFormulaColumnsAndSnapshotRestoreKeepFooter(): void
    {
        $this->updateColumn('price', ['footer' => 'sum']);
        $this->row(['price' => '1.5']);
        $this->row(['price' => '2']);
        $f = sheetsTableFooter($this->tid, [], $this->db)['footers'];
        $this->assertSame([['column_id' => $this->id('price'), 'slug' => 'price', 'aggregate' => 'sum', 'value' => '3.5', 'errors' => null]], $f);

        $snapV = sheetsSnapshotWorkbook($this->wbId, ['expected_version' => $this->v()], 1, $this->db)['revision']['version'];
        $snapCols = array_column(sheetsRequireRevision($this->wbId, $snapV, $this->db)['snapshot']['tables'][0]['columns'], null, 'slug');
        $this->assertSame('sum', $snapCols['price']['footer']);
        $this->updateColumn('price', ['footer' => null]);
        sheetsRestoreRevision($this->wbId, $snapV, ['expected_version' => $this->v()], 1, $this->db);
        $this->assertSame('sum', sheetsRequireColumn($this->id('price'), $this->db)['footer']);
    }
}
