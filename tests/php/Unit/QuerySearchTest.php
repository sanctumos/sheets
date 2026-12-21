<?php
declare(strict_types=1);

namespace SanctumSheets\Tests\Unit;

use PDO;
use SanctumSheets\Tests\TestCase;

final class QuerySearchTest extends TestCase
{
    private PDO $db;
    private array $alice;
    private array $wb;
    private int $tid;
    /** @var array<string,array> slug => column */
    private array $cols = [];
    /** @var array<string,int> label => row id */
    private array $rows = [];

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['__sheets_test_mode'] = true;
        $_GET = [];
        require_once __DIR__ . '/../../../public/includes/search.php';
        $this->db = $this->memDb();
        $GLOBALS['__sheets_db'] = $this->db;
        $this->alice = sheetsCreateUser(['username' => 'alice', 'email' => 'alice@example.com', 'password' => 'password-123'], $this->db);
        $this->wb = sheetsCreateWorkbook(['title' => 'Pipeline'], $this->alice['id'], $this->db);
        $this->tid = sheetsCreateTable($this->wb['id'], ['name' => 'Deals', 'expected_version' => 1], $this->alice['id'], $this->db)['table']['id'];
        $v = 2;
        foreach ([
            ['name' => 'Name'],
            ['name' => 'Amount', 'col_type' => 'number'],
            ['name' => 'Close', 'col_type' => 'date'],
            ['name' => 'Done', 'col_type' => 'checkbox'],
            ['name' => 'Stage', 'col_type' => 'single_select', 'options' => [
                ['label' => 'Lead', 'slot' => 1], ['label' => 'Won', 'slot' => 4], ['label' => 'Lost, maybe', 'slot' => 2]]],
            ['name' => 'Double', 'col_type' => 'number', 'formula' => '= [Amount] * 2'],
        ] as $def) {
            $out = sheetsCreateColumn($this->tid, $def + ['expected_version' => $v], $this->alice['id'], $this->db);
            $v = $out['workbook']['version'];
            $this->cols[$out['column']['slug']] = $out['column'];
        }
        foreach ([
            'acme' => ['name' => 'Acme', 'amount' => '100', 'close' => '2026-01-10', 'done' => '1', 'stage' => 'Won'],
            'beta' => ['name' => 'beta', 'amount' => '-5', 'done' => '0', 'stage' => 'Lead'],
            'blank' => ['close' => '2026-03-01', 'stage' => 'Won'],
            'cafe' => ['name' => 'Café Zed', 'amount' => '12.5', 'close' => '2026-02-15', 'done' => '1'],
            'alpha' => ['name' => 'alpha', 'amount' => '100', 'close' => '2025-12-31', 'stage' => 'Lost, maybe'],
        ] as $k => $cells) {
            $this->rows[$k] = sheetsCreateRow($this->tid, ['cells' => $cells], $this->alice['id'], $this->db)['id'];
        }
        // P2-2 stores evaluated results; the filter/sort tests below pin their own stored values (a non-numeric
        // legacy value and empties) to exercise the stored-value path, so overwrite them directly.
        $double = fn (string $k): string => sheetsRequireRow($this->rows[$k], $this->db)['cells'][$this->cols['double']['id']];
        $this->assertSame(['200', '-10', '0', '25', '200'], array_map($double, ['acme', 'beta', 'blank', 'cafe', 'alpha']));
        $this->db->prepare("UPDATE sheet_cells SET value_text = '' WHERE column_id = :c")->execute([':c' => $this->cols['double']['id']]);
        $this->db->prepare('UPDATE sheet_cells SET value_text = :v WHERE row_id = :r AND column_id = :c')
            ->execute([':v' => '200', ':r' => $this->rows['acme'], ':c' => $this->cols['double']['id']]);
        $this->db->prepare('UPDATE sheet_cells SET value_text = :v WHERE row_id = :r AND column_id = :c')
            ->execute([':v' => '#ERR', ':r' => $this->rows['beta'], ':c' => $this->cols['double']['id']]);
        $this->wb = sheetsRequireWorkbook($this->wb['id'], false, $this->db);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__sheets_test_mode']);
        $_GET = [];
        parent::tearDown();
    }

    private function code(callable $fn): string
    {
        try {
            $fn();
        } catch (\SheetsDomainException $e) {
            return $e->errorCode;
        }
        $this->fail('expected a domain exception');
    }

    /** Row keys (setUp labels) returned for the given query params. */
    private function q(array $params): array
    {
        $flip = array_flip($this->rows);
        return array_map(static fn(array $r): string => $flip[$r['id']], sheetsQueryRows($this->tid, $params, $this->db)['rows']);
    }

    private function f(string ...$conds): array
    {
        return $this->q(['f' => $conds]);
    }

    public function testNoQueryKeepsStoredOrderAndMeta(): void
    {
        $out = sheetsQueryRows($this->tid, [], $this->db);
        $this->assertSame(['acme', 'beta', 'blank', 'cafe', 'alpha'], $this->q([]));
        $this->assertSame([5, 5, 200, 0, null, []], [$out['total'], $out['matched'], $out['limit'], $out['offset'], $out['sort'], $out['filters']]);
        $this->assertSame(['beta', 'blank'], $this->q(['limit' => 2, 'offset' => 1]));
        $this->assertSame(1000, sheetsQueryRows($this->tid, ['limit' => 5000], $this->db)['limit']);
        $this->assertCount(5, sheetsListRows($this->tid, ['limit' => PHP_INT_MAX], $this->db));
        $this->assertSame(['acme'], array_map(fn($r) => array_flip($this->rows)[$r['id']], sheetsListRows($this->tid, ['f' => 'name:contains:ACM'], $this->db)));
    }

    public function testTextContainsIsCaseInsensitiveIncludingUnicode(): void
    {
        $this->assertSame(['acme'], $this->f('name:contains:ACM'));
        $this->assertSame(['cafe'], $this->f('name:contains:CAFÉ'));
        $this->assertSame(['beta'], $this->f('name:contains: ET '), 'value trimmed');
        $this->assertNotContains('blank', $this->f('name:contains:a'), 'empty name never matches');
        $this->assertSame('validation.invalid_filter', $this->code(fn() => $this->f('name:contains:')));
        $this->assertSame('validation.invalid_filter', $this->code(fn() => $this->f('name:eq:1')));
    }

    public function testNumberOps(): void
    {
        $this->assertSame(['acme', 'alpha'], $this->f('amount:eq:100'));
        $this->assertSame(['acme', 'alpha'], $this->f('amount:eq:100.0'));
        $this->assertSame(['beta', 'cafe'], $this->f('amount:ne:100'), 'empty does not match ne');
        $this->assertSame(['beta', 'cafe'], $this->f('amount:lt:50'));
        $this->assertSame(['acme', 'cafe', 'alpha'], $this->f('amount:gt:-5'));
        $this->assertSame(['blank'], $this->f('amount:empty'));
        $this->assertSame(['blank'], $this->f('amount:empty:'));
        $this->assertSame('validation.invalid_filter', $this->code(fn() => $this->f('amount:gt:ten')));
        $this->assertSame('validation.invalid_filter', $this->code(fn() => $this->f('amount:contains:1')));
        $this->assertSame('validation.invalid_filter', $this->code(fn() => $this->f('amount:empty:3')));
        // Formula column filters by its result type over the stored value; non-numeric results never match.
        $this->assertSame(['acme'], $this->f('double:gt:0'));
        $this->assertSame(['blank', 'cafe', 'alpha'], $this->f('double:empty'));
    }

    public function testDateOps(): void
    {
        $this->assertSame(['acme', 'cafe'], $this->f('close:between:2026-01-01,2026-02-28'));
        $this->assertSame(['acme', 'blank', 'cafe'], $this->f('close:between:2026-01-10, 2026-03-01'), 'inclusive');
        $this->assertSame(['alpha'], $this->f('close:before:2026-01-01'), 'empty never before');
        $this->assertSame(['blank', 'cafe'], $this->f('close:after:2026-01-10'));
        $this->assertSame(['beta'], $this->f('close:empty'));
        foreach (['close:between:2026-02-01', 'close:between:2026-03-01,2026-01-01', 'close:before:2026-02-30', 'close:after:', 'close:contains:2026'] as $bad) {
            $this->assertSame('validation.invalid_filter', $this->code(fn() => $this->f($bad)), $bad);
        }
    }

    public function testCheckboxOps(): void
    {
        $this->assertSame(['acme', 'cafe'], $this->f('done:checked'));
        $this->assertSame(['beta', 'blank', 'alpha'], $this->f('done:unchecked'), 'empty and 0');
        $this->assertSame('validation.invalid_filter', $this->code(fn() => $this->f('done:checked:1')));
        $this->assertSame('validation.invalid_filter', $this->code(fn() => $this->f('done:empty')));
    }

    public function testSelectAnyOf(): void
    {
        $this->assertSame(['acme', 'beta', 'blank'], $this->f('stage:any:Won,Lead'));
        $this->assertSame(['alpha'], $this->f('stage:any:Lost\, maybe'), 'escaped comma inside a label');
        $this->assertSame([], $this->f('stage:any:Gone'), 'unknown label matches nothing');
        $this->assertSame('validation.invalid_filter', $this->code(fn() => $this->f('stage:any: , ')));
        $this->assertSame('validation.invalid_filter', $this->code(fn() => $this->f('stage:eq:Won')));
    }

    public function testFiltersAndTogetherAndValidate(): void
    {
        $this->assertSame(['acme'], $this->f('stage:any:Won', 'amount:gt:0'));
        $this->assertSame(['acme'], $this->q(['filters' => ['STAGE:ANY:Won', 'done:checked']]), 'filters alias, slug/op case-folded');
        $this->assertSame(['blank'], $this->q(['f' => 'stage:any:Won', 'sort' => 'amount', 'limit' => 1, 'offset' => 1]));
        foreach ([['nope:contains:x'], ['name'], [''], [['x']], ['name:contains:a', 'name:contains:b']] as $bad) {
            $this->assertSame('validation.invalid_filter', $this->code(fn() => $this->q(['f' => $bad])), json_encode($bad));
        }
        $e = null;
        try {
            $this->f('ghost:contains:x');
        } catch (\SheetsValidationException $e) {
        }
        $this->assertSame(['column' => 'ghost'], $e?->details);
        $out = sheetsQueryRows($this->tid, ['f' => ['stage:any:Won,Lead', 'close:between:2026-01-01,2026-12-31']], $this->db);
        $this->assertSame([5, 2], [$out['total'], $out['matched']]);
        $this->assertSame([['column' => 'stage', 'op' => 'any', 'value' => ['Won', 'Lead']],
            ['column' => 'close', 'op' => 'between', 'value' => ['2026-01-01', '2026-12-31']]], $out['filters']);
    }

    public function testSortOneKeyEmptiesLastBothWays(): void
    {
        $this->assertSame(['beta', 'cafe', 'acme', 'alpha', 'blank'], $this->q(['sort' => 'amount']), 'numeric, ties by sort_order');
        $this->assertSame(['acme', 'alpha', 'cafe', 'beta', 'blank'], $this->q(['sort' => '-amount']));
        $this->assertSame(['acme', 'alpha', 'beta', 'cafe', 'blank'], $this->q(['sort' => 'name']), 'case-insensitive');
        $this->assertSame(['cafe', 'beta', 'alpha', 'acme', 'blank'], $this->q(['sort' => '-name']));
        $this->assertSame(['alpha', 'acme', 'cafe', 'blank', 'beta'], $this->q(['sort' => 'close']));
        $this->assertSame(['blank', 'cafe', 'acme', 'alpha', 'beta'], $this->q(['sort' => '-close']));
        $this->assertSame(['beta', 'blank', 'alpha', 'acme', 'cafe'], $this->q(['sort' => 'done']), 'checkbox 0/1, empty = 0');
        $this->assertSame(['acme', 'cafe', 'beta', 'blank', 'alpha'], $this->q(['sort' => '-done']));
        $this->assertSame(['beta', 'alpha', 'acme', 'blank', 'cafe'], $this->q(['sort' => 'stage']));
        $this->assertSame(['acme', 'blank', 'alpha', 'beta', 'cafe'], $this->q(['sort' => '-stage']));
        $this->assertSame(['acme', 'beta', 'blank', 'cafe', 'alpha'], $this->q(['sort' => '-double']), 'non-numeric result sorts with empties');
        $this->assertSame(['beta', 'cafe', 'acme', 'alpha', 'blank'], $this->q(['sort' => (string)$this->cols['amount']['id']]), 'column id');
        $out = sheetsQueryRows($this->tid, ['sort' => '-amount'], $this->db);
        $this->assertSame(['column' => 'amount', 'direction' => 'desc'], $out['sort']);
        foreach (['nope', '-nope', 'amount,name', '999999', ['amount']] as $bad) {
            $this->assertSame('validation.invalid_sort', $this->code(fn() => $this->q(['sort' => $bad])), json_encode($bad));
        }
    }

    public function testWindowAppliesAfterFilterOverWholeTable(): void
    {
        for ($i = 0; $i < 250; $i++) {
            sheetsCreateRow($this->tid, ['cells' => ['name' => "bulk $i", 'amount' => (string)$i]], $this->alice['id'], $this->db);
        }
        $out = sheetsQueryRows($this->tid, ['f' => 'name:contains:bulk', 'sort' => '-amount'], $this->db);
        $this->assertSame([255, 250, 200, 200], [$out['total'], $out['matched'], $out['limit'], count($out['rows'])]);
        $this->assertSame('249', $out['rows'][0]['cells'][$this->cols['amount']['id']], 'sort over the whole table, not a window');
        $page2 = sheetsQueryRows($this->tid, ['f' => 'name:contains:bulk', 'sort' => '-amount', 'offset' => 200], $this->db);
        $this->assertCount(50, $page2['rows']);
        $this->assertSame('0', $page2['rows'][49]['cells'][$this->cols['amount']['id']]);
        $this->assertSame($this->wb['version'], sheetsRequireWorkbook($this->wb['id'], false, $this->db)['version'], 'reads never bump version');
    }

    public function testQueryStringList(): void
    {
        $qs = 'table_id=1&f=status%3Aany%3AWon%2CLost&f=a:contains:x+y&f[]=b:checked&f%5B3%5D=c:empty&ff=no&f=&&sort=-x';
        $this->assertSame(['status:any:Won,Lost', 'a:contains:x y', 'b:checked', 'c:empty', ''], sheetsQueryStringList($qs, 'f'));
        $this->assertSame([], sheetsQueryStringList('', 'f'));
    }

    // ------------------------------------------------------------------ search

    public function testSanitizeAndRenderHelpers(): void
    {
        $this->assertSame('"acme" "corp"* "big deal"', sheetsSanitizeFtsQuery('acme corp* "big deal"'));
        $this->assertSame('"a" "OR b"', sheetsSanitizeFtsQuery('a OR(b'), 'punctuation is inert');
        $this->assertSame('"OR"', sheetsSanitizeFtsQuery('OR'), 'operators become inert quoted terms');
        $this->assertSame('', sheetsSanitizeFtsQuery('!!! "" -'));
        $this->assertSame(32, substr_count(sheetsSanitizeFtsQuery(str_repeat('w ', 50)), '"w"'));
        $this->assertSame('&lt;b&gt;<mark>x</mark>', sheetsRenderMarked("<b>\u{E000}x\u{E001}"));
        $this->assertSame(['Acme', 'Corp'], sheetsMarkedTokens("\u{E000}Acme Corp\u{E001} and \u{E000}acme\u{E001}"));
        $this->assertNull(sheetsTokenRegex([]));
        $long = str_repeat('lorem ', 20) . 'needle ' . str_repeat('ipsum ', 40);
        $snip = sheetsCellSnippet($long, ['needle']);
        $this->assertStringStartsWith('…', $snip);
        $this->assertStringEndsWith('…', $snip);
        $this->assertStringContainsString('<mark>needle</mark>', $snip);
        $this->assertSame('a &amp; b', sheetsCellSnippet('a & b', []));
        $this->assertSame('<mark>Acme</mark> Acmeville', sheetsCellSnippet('Acme Acmeville', ['acme']), 'whole words only');
    }

    public function testSearchGroupsAndSnippets(): void
    {
        $second = sheetsCreateWorkbook(['title' => 'Acme <Archive>'], $this->alice['id'], $this->db);
        $r = sheetsSearch('acme', [], $this->db);
        $this->assertSame([1, 1], [$r['total_workbooks'], $r['total_rows']]);
        $this->assertSame($second['id'], $r['workbooks'][0]['workbook_id']);
        $this->assertSame('<mark>Acme</mark> &lt;Archive&gt;', $r['workbooks'][0]['title_html']);
        $this->assertSame(0, $r['workbooks'][0]['table_count']);
        $hit = $r['rows'][0];
        $this->assertSame([$this->wb['id'], 'Pipeline', $this->tid, 'Deals', $this->rows['acme'], 'Acme'],
            [$hit['workbook_id'], $hit['workbook_title'], $hit['table_id'], $hit['table_name'], $hit['row_id'], $hit['first_column_value']]);
        $this->assertSame(['id' => $this->cols['name']['id'], 'slug' => 'name', 'name' => 'Name'], $hit['column']);
        $this->assertSame('Name: <mark>Acme</mark>', $hit['snippet']);

        // Matching column is found past the first column; diacritics fold; prefix search.
        $r = sheetsSearch('cafe', [], $this->db);
        $this->assertSame('Name: <mark>Café</mark> Zed', $r['rows'][0]['snippet']);
        $r = sheetsSearch('lea*', [], $this->db);
        $this->assertSame([$this->rows['beta']], array_column($r['rows'], 'row_id'));
        $this->assertSame('Stage: <mark>Lead</mark>', $r['rows'][0]['snippet']);
        $won = array_column(sheetsSearch('won', [], $this->db)['rows'], 'first_column_value', 'row_id');
        $this->assertSame('', $won[$this->rows['blank']], 'blank first column');

        // A workbook-title word does not match every row; checkbox values are not indexed.
        $this->assertSame([1, 0], [sheetsSearch('pipeline', [], $this->db)['total_workbooks'], sheetsSearch('pipeline', [], $this->db)['total_rows']]);
        $this->assertSame(0, sheetsSearch('1', [], $this->db)['total_rows']);
        $this->assertSame([], sheetsSearch('?!', [], $this->db)['rows'], 'punctuation-only = no results');
    }

    public function testSearchFindsCellAfterSaveScopeTrashAndPaging(): void
    {
        $this->assertSame(0, sheetsSearch('zanzibar', [], $this->db)['total_rows']);
        $row = sheetsRequireRow($this->rows['beta'], $this->db);
        sheetsUpdateRow($row['id'], ['expected_version' => $row['version'], 'cells' => ['name' => 'Zanzibar trading']], $this->alice['id'], $this->db);
        $r = sheetsSearch('zanzibar', [], $this->db);
        $this->assertSame([$this->rows['beta']], array_column($r['rows'], 'row_id'));
        $this->assertSame('Name: <mark>Zanzibar</mark> trading', $r['rows'][0]['snippet']);

        $other = sheetsCreateWorkbook(['title' => 'Other'], $this->alice['id'], $this->db);
        $ot = sheetsCreateTable($other['id'], ['name' => 'T', 'expected_version' => 1], $this->alice['id'], $this->db)['table']['id'];
        sheetsCreateColumn($ot, ['name' => 'Note', 'expected_version' => 2], $this->alice['id'], $this->db);
        sheetsCreateRow($ot, ['cells' => ['note' => 'zanzibar too']], $this->alice['id'], $this->db);
        $this->assertSame(2, sheetsSearch('zanzibar', [], $this->db)['total_rows']);
        $scoped = sheetsSearch('zanzibar', ['workbook_id' => (string)$other['id']], $this->db);
        $this->assertSame([1, $other['id'], $other['id']], [$scoped['total_rows'], $scoped['workbook_id'], $scoped['rows'][0]['workbook_id']]);
        $this->assertSame([], sheetsSearch('pipeline', ['workbook_id' => $other['id']], $this->db)['workbooks']);

        $paged = sheetsSearch('zanzibar', ['limit' => '1', 'offset' => '1'], $this->db);
        $this->assertSame([1, 1, 2, 1], [$paged['limit'], $paged['offset'], $paged['total_rows'], count($paged['rows'])]);
        $this->assertSame(100, sheetsSearch('x', ['limit' => 500], $this->db)['limit']);

        sheetsTrashWorkbook($other['id'], $this->alice['id'], null, $this->db);
        $this->assertSame([$this->wb['id']], array_column(sheetsSearch('zanzibar', [], $this->db)['rows'], 'workbook_id'));
        $this->assertSame(0, sheetsSearch('other', [], $this->db)['total_workbooks']);
        $this->assertSame('workbook.not_found', $this->code(fn() => sheetsSearch('zanzibar', ['workbook_id' => $other['id']], $this->db)));
        $this->assertSame('validation.missing_workbook_id', $this->code(fn() => sheetsSearch('zanzibar', ['workbook_id' => 'abc'], $this->db)));
        $this->assertSame('validation.missing_query', $this->code(fn() => sheetsSearch('   ', [], $this->db)));
        $this->assertSame('validation.invalid_query', $this->code(fn() => sheetsSearch(str_repeat('a', 501), [], $this->db)));
    }

    public function testRowHitFallsBackWhenIndexLagsCells(): void
    {
        // Change a cell behind the index's back: the hit has no matching column, snippet comes from indexed text.
        $this->db->prepare('UPDATE sheet_cells SET value_text = :v WHERE row_id = :r AND column_id = :c')
            ->execute([':v' => 'Renamed', ':r' => $this->rows['acme'], ':c' => $this->cols['name']['id']]);
        $hit = sheetsSearch('acme', [], $this->db)['rows'][0];
        $this->assertNull($hit['column']);
        $this->assertStringStartsWith('<mark>Acme</mark>', $hit['snippet']);
        $this->assertSame('Renamed', $hit['first_column_value']);
        $this->assertSame('', sheetsShapeRowHit(['workbook_id' => 1, 'workbook_title' => 'W', 'table_id' => 1, 'table_name' => 'T', 'row_id' => 1, 'hl' => ''], [], [], [])['first_column_value']);
    }
}
