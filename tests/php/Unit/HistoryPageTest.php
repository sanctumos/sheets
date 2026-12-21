<?php
declare(strict_types=1);

namespace SanctumSheets\Tests\Unit;

use PDO;
use SanctumSheets\Tests\TestCase;
use SheetsNotFoundException;
use SheetsPageRedirect;

/** P5-2: revision History — the cell diff (L9 row names), summary line, table.sheet-diff, drawer fragments, history.php, restore. */
final class HistoryPageTest extends TestCase
{
    private PDO $db;
    private string $publicDir;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../../public/includes/layout.php';
        require_once __DIR__ . '/../../../public/includes/workbooks.php';
        require_once __DIR__ . '/../../../public/includes/history.php';
        $GLOBALS['__sheets_test_mode'] = true;
        $_SESSION = [];
        $_SERVER = ['REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '127.0.0.1'];
        $_GET = $_POST = [];
        unset($GLOBALS['__sheets_layout'], $GLOBALS['__sheets_page_status'], $GLOBALS['__sheets_http_sender']);
        $this->db = $this->memDb();
        $GLOBALS['__sheets_db'] = $this->db;
        $this->publicDir = (string)realpath(__DIR__ . '/../../../public');
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__sheets_test_mode'], $GLOBALS['__sheets_layout'], $GLOBALS['__sheets_page_status'], $GLOBALS['__sheets_http_sender']);
        $_SESSION = [];
        $_SERVER = [];
        $_GET = $_POST = [];
        parent::tearDown();
    }

    // ------------------------------------------------------------ helpers

    private function user(string $name = 'alice', array $extra = []): array
    {
        return sheetsCreateUser(array_merge(['username' => $name, 'email' => "$name@example.com", 'password' => 'password-123', 'display_name' => ucfirst($name)], $extra), $this->db);
    }

    private function agent(string $name = 'scout'): array
    {
        return sheetsCreateUser(['username' => $name, 'email' => "$name@example.com", 'account_type' => 'agent', 'display_name' => ucfirst($name)], $this->db);
    }

    /** @return array{0:string,1:?SheetsPageRedirect} */
    private function page(string $file, string $method = 'GET', array $get = [], array $post = []): array
    {
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REQUEST_URI'] = '/' . $file . ($get ? '?' . http_build_query($get) : '');
        $_GET = $get;
        $_POST = $post;
        unset($GLOBALS['__sheets_layout'], $GLOBALS['__sheets_page_status']);
        $redirect = null;
        ob_start();
        try {
            include $this->publicDir . '/' . $file;
        } catch (SheetsPageRedirect $r) {
            $redirect = $r;
        } finally {
            $out = (string)ob_get_clean();
        }
        return [$out, $redirect];
    }

    /** POST with a valid CSRF token. */
    private function post(string $file, array $post, array $get = []): array
    {
        return $this->page($file, 'POST', $get, $post + ['csrf_token' => sheetsCsrfToken()]);
    }

    private function signIn(array $user): void
    {
        $_SESSION['sheets_user_id'] = $user['id'];
        unset($_SESSION['sheets_flash']);
    }

    private function contextFrom(string $html): array
    {
        $this->assertSame(1, preg_match("/<main id=\"sheet-main\"[^>]*data-companion-context='([^']*)'/", $html, $m));
        $ctx = json_decode(html_entity_decode($m[1], ENT_QUOTES), true);
        $this->assertIsArray($ctx);
        return $ctx;
    }

    /** @return list<string> */
    private function flashes(): array
    {
        return array_column(is_array($_SESSION['sheets_flash'] ?? null) ? $_SESSION['sheets_flash'] : [], 'message');
    }

    private function version(int $wbId): int
    {
        return sheetsRequireWorkbook($wbId, true, $this->db)['version'];
    }

    private function setCells(int $rowId, array $cells, int $uid): array
    {
        $row = sheetsRequireRow($rowId, $this->db);
        return sheetsUpdateRow($rowId, ['cells' => $cells, 'expected_version' => $row['version']], $uid, $this->db);
    }

    private function snapshot(int $wbId, int $uid, string $note = 'Checkpoint'): int
    {
        return sheetsSnapshotWorkbook($wbId, ['change_summary' => $note], $uid, $this->db)['workbook']['version'];
    }

    /**
     * Workbook "Pipeline": Table 1 (Name text, Amount number) with rows Acme/10, Beta, (blank)/5, cut as revision A.
     * After A: Acme → Acme Corp and 10 → 12, (blank) 5 → 6, Beta deleted, Gamma + a blank row added, then a formula
     * column Weighted = [Amount] × 2 (which bumps the version, so A is no longer current).
     *
     * @return array{wb:int, table:int, name:int, amount:int, a:int, rows:array<string,int>}
     */
    private function scenario(array $u): array
    {
        $made = sheetsCreateWorkbookForUi($u['id'], 'Pipeline', $this->db);
        $wbId = $made['workbook']['id'];
        $tid = $made['table']['id'];
        $amount = sheetsCreateColumn($tid, ['name' => 'Amount', 'col_type' => 'number', 'expected_version' => $this->version($wbId)], $u['id'], $this->db)['column']['id'];
        $acme = $made['row']['id'];
        $this->setCells($acme, ['name' => 'Acme', 'amount' => '10'], $u['id']);
        $beta = sheetsCreateRow($tid, ['cells' => ['name' => 'Beta']], $u['id'], $this->db)['id'];
        $blank = sheetsCreateRow($tid, ['cells' => ['amount' => '5']], $u['id'], $this->db)['id'];
        $a = $this->snapshot($wbId, $u['id']);

        $this->setCells($acme, ['name' => 'Acme Corp', 'amount' => '12'], $u['id']);
        $this->setCells($blank, ['amount' => '6'], $u['id']);
        sheetsDeleteRow($beta, ['expected_version' => sheetsRequireRow($beta, $this->db)['version']], $u['id'], $this->db);
        $gamma = sheetsCreateRow($tid, ['cells' => ['name' => 'Gamma']], $u['id'], $this->db)['id'];
        $newBlank = sheetsCreateRow($tid, ['cells' => []], $u['id'], $this->db)['id'];
        sheetsCreateColumn($tid, ['name' => 'Weighted', 'col_type' => 'number', 'formula' => '= [Amount] × 2', 'expected_version' => $this->version($wbId)], $u['id'], $this->db);
        return ['wb' => $wbId, 'table' => $tid, 'name' => $made['column']['id'], 'amount' => $amount, 'a' => $a,
            'rows' => ['acme' => $acme, 'beta' => $beta, 'blank' => $blank, 'gamma' => $gamma, 'new_blank' => $newBlank]];
    }

    /** @return list<array> lines matching all of $where */
    private function linesWhere(array $diff, array $where): array
    {
        return array_values(array_filter($diff['lines'], static function (array $l) use ($where): bool {
            foreach ($where as $k => $v) {
                if (($l[$k] ?? null) !== $v) {
                    return false;
                }
            }
            return true;
        }));
    }

    // ------------------------------------------------------------ diff: row names (L9)

    public function testDiffNamesRowsByFirstColumnAsOfTheOlderRevision(): void
    {
        $u = $this->user();
        $s = $this->scenario($u);
        $current = $this->version($s['wb']);
        $this->assertGreaterThan($s['a'], $current);
        $cmp = sheetsHistoryCompare($s['wb'], $s['a'], $current, $this->db);
        $this->assertTrue($cmp['b_live']);
        $this->assertFalse($cmp['a_live']);
        $diff = $cmp['diff'];

        // The renamed row keeps its OLD name; the first-column change itself is an ordinary line under that name.
        $name = $this->linesWhere($diff, ['kind' => 'cell', 'row' => 'Acme', 'column' => 'Name']);
        $this->assertCount(1, $name);
        $this->assertSame(['op' => 'chg', 'before' => 'Acme', 'after' => 'Acme Corp'], array_intersect_key($name[0], ['op' => 1, 'before' => 1, 'after' => 1]));
        $amount = $this->linesWhere($diff, ['kind' => 'cell', 'row' => 'Acme', 'column' => 'Amount']);
        $this->assertSame(['10', '12'], [$amount[0]['before'], $amount[0]['after']]);
        $this->assertSame([], $this->linesWhere($diff, ['row' => 'Acme Corp']), 'never named by the newer value');

        // Empty first cell -> (blank); deleted row named on the old side; added rows by their new-side value.
        $blank = $this->linesWhere($diff, ['kind' => 'cell', 'row' => '(blank)', 'column' => 'Amount', 'op' => 'chg']);
        $this->assertSame(['5', '6'], [$blank[0]['before'], $blank[0]['after']]);
        $this->assertCount(1, $this->linesWhere($diff, ['kind' => 'row', 'op' => 'del', 'row' => 'Beta']));
        $this->assertSame('Beta', $this->linesWhere($diff, ['kind' => 'cell', 'op' => 'del', 'row' => 'Beta', 'column' => 'Name'])[0]['before']);
        $this->assertCount(1, $this->linesWhere($diff, ['kind' => 'row', 'op' => 'add', 'row' => 'Gamma']));
        $this->assertCount(1, $this->linesWhere($diff, ['kind' => 'row', 'op' => 'add', 'row' => '(blank)']));
        $this->assertSame('Gamma', $this->linesWhere($diff, ['kind' => 'cell', 'op' => 'add', 'row' => 'Gamma', 'column' => 'Name'])[0]['after']);

        // Never a row number or an A1 address.
        foreach ($diff['lines'] as $l) {
            if ($l['row'] !== null) {
                $this->assertDoesNotMatchRegularExpression('/^(Row\s*)?#?\d+$|^[A-Z]+\d+$/', $l['row']);
                $this->assertContains($l['row'], ['Acme', 'Beta', '(blank)', 'Gamma'], 'only first-column names');
            }
        }

        // Structural words + the summary line.
        $col = $this->linesWhere($diff, ['kind' => 'column', 'op' => 'add']);
        $this->assertSame('+ column Weighted (formula)', $col[0]['text']);
        $sum = $diff['summary'];
        $this->assertSame([2, 1, 3, 1], [$sum['rows_added'], $sum['rows_deleted'], $sum['cells_changed'], $sum['columns_added']]);
        $this->assertSame(['Table 1' => 3], $sum['cells_changed_by_table']);
        $this->assertSame(['Table 1' => 3 + 1 /* Beta */ + 1 /* Gamma */ + 2 /* Weighted of new rows */], $sum['cells_touched_by_table']);
        $this->assertSame('2 rows added · 1 row deleted · 3 cells changed · 1 column added', $cmp['summary_text']);

        // Rendered: escaped, before/after hooks and screen-reader prefixes, no row numbers.
        $html = sheetsRenderDiffTable($diff);
        $this->assertStringStartsWith('<table class="table sheet-diff"', $html);
        $this->assertStringContainsString('<tr class="sheet-diff__row" data-op="chg" data-kind="cell"><td class="sheet-diff__table">Table 1</td><td class="sheet-diff__rowname">Acme</td><td class="sheet-diff__col">Name</td>'
            . '<td class="sheet-diff__del"><span class="visually-hidden">before: </span><span class="sheet-diff__glyph" aria-hidden="true">−</span> Acme</td>'
            . '<td class="sheet-diff__add"><span class="visually-hidden">after: </span><span class="sheet-diff__glyph" aria-hidden="true">+</span> Acme Corp</td></tr>', $html);
        $this->assertStringContainsString('<tr class="sheet-diff__group"><th scope="colgroup" colspan="5">Table 1</th></tr>', $html);
        $this->assertStringContainsString('data-op="add" data-kind="column"', $html);
        $this->assertStringContainsString('data-op="del" data-kind="row"', $html);
        $this->assertStringContainsString('<th scope="col" class="sheet-diff__del-h"><span aria-hidden="true">−</span> before</th>', $html);
        $this->assertSame(substr_count($html, 'class="sheet-diff__row"'), count($diff['lines']));
    }

    public function testRowNamesUseTheOldSideFirstColumnBySortOrder(): void
    {
        // Pure snapshots: the first column is the lowest sort_order on the OLD side, even if the new side reorders.
        $old = ['workbook' => ['title' => 'W'], 'tables' => [[
            'id' => 1, 'name' => 'T', 'sort_order' => 1,
            'columns' => [['id' => 11, 'name' => 'B', 'col_type' => 'text', 'sort_order' => 2], ['id' => 10, 'name' => 'A', 'col_type' => 'text', 'sort_order' => 1]],
            'rows' => [['id' => 100, 'sort_order' => 1, 'cells' => [10 => 'alpha', 11 => 'x']]],
        ]]];
        $new = $old;
        $new['tables'][0]['columns'][0]['sort_order'] = 0; // B is now first on the new side
        $new['tables'][0]['rows'][0]['cells'] = [10 => 'alpha', 11 => 'y'];
        $new['tables'][0]['rows'][] = ['id' => 101, 'sort_order' => 2, 'cells' => [10 => 'ignored', 11 => 'beta']];
        $diff = sheetsDiffSnapshots($old, $new);
        $this->assertSame('alpha', $diff['lines'][0]['row']);
        $this->assertSame(['B', 'x', 'y'], [$diff['lines'][0]['column'], $diff['lines'][0]['before'], $diff['lines'][0]['after']]);
        $this->assertSame(['add', 'row', 'beta'], [$diff['lines'][1]['op'], $diff['lines'][1]['kind'], $diff['lines'][1]['row']], 'added rows: new-side first column');

        // A table with no columns names rows (blank); whitespace-only is (blank) too.
        $old['tables'][0]['columns'] = [];
        $this->assertSame('(blank)', sheetsHistoryRowName([], $old['tables'][0]['rows'][0]));
        $this->assertSame('(blank)', sheetsHistoryRowName([10 => ['id' => 10, 'col_type' => 'text']], ['cells' => [10 => '   ']]));
        $this->assertSame('TRUE', sheetsHistoryRowName([10 => ['id' => 10, 'col_type' => 'checkbox']], ['cells' => ['10' => '1']]));
        $this->assertSame('', sheetsHistoryCell(['cells' => 'bad'], 3));
    }

    // ------------------------------------------------------------ diff: structural lines in words

    public function testStructuralLinesReadInWords(): void
    {
        $u = $this->user();
        $made = sheetsCreateWorkbookForUi($u['id'], 'Deals', $this->db);
        $wbId = $made['workbook']['id'];
        $tid = $made['table']['id'];
        $v = fn(): int => $this->version($wbId);
        $status = sheetsCreateColumn($tid, ['name' => 'Status', 'col_type' => 'text', 'expected_version' => $v()], $u['id'], $this->db)['column'];
        $notes = sheetsCreateColumn($tid, ['name' => 'Notes', 'col_type' => 'text', 'expected_version' => $v()], $u['id'], $this->db)['column'];
        $amount = sheetsCreateColumn($tid, ['name' => 'Amount', 'col_type' => 'number', 'expected_version' => $v()], $u['id'], $this->db)['column'];
        $calc = sheetsCreateColumn($tid, ['name' => 'Calc', 'col_type' => 'number', 'formula' => '= [Amount] * 2', 'expected_version' => $v()], $u['id'], $this->db)['column'];
        $notesTable = sheetsCreateTable($wbId, ['name' => 'Notes', 'expected_version' => $v()], $u['id'], $this->db)['table'];
        $noteCol = sheetsCreateColumn($notesTable['id'], ['name' => 'Text', 'col_type' => 'text', 'expected_version' => $v()], $u['id'], $this->db)['column'];
        foreach (['n1', 'n2', 'n3'] as $n) {
            sheetsCreateRow($notesTable['id'], ['cells' => [$noteCol['id'] => $n]], $u['id'], $this->db);
        }
        $other = sheetsCreateTable($wbId, ['name' => 'Old name', 'expected_version' => $v()], $u['id'], $this->db)['table'];
        $a = $this->snapshot($wbId, $u['id'], 'Before the redesign');

        sheetsUpdateColumn($status['id'], ['col_type' => 'single_select', 'options' => [['label' => 'Open', 'slot' => 1]], 'expected_version' => $v()], $u['id'], $this->db);
        sheetsDeleteColumn($notes['id'], ['expected_version' => $v()], $u['id'], $this->db);
        sheetsUpdateColumn($amount['id'], ['name' => 'Value', 'expected_version' => $v()], $u['id'], $this->db);
        sheetsUpdateColumn($calc['id'], ['formula' => '= [Value] * 3', 'expected_version' => $v()], $u['id'], $this->db);
        sheetsCreateColumn($tid, ['name' => 'Done', 'col_type' => 'checkbox', 'expected_version' => $v()], $u['id'], $this->db);
        sheetsDeleteTable($notesTable['id'], ['expected_version' => $v()], $u['id'], $this->db);
        sheetsUpdateTable($other['id'], ['name' => 'Contacts', 'expected_version' => $v()], $u['id'], $this->db);
        $added = sheetsCreateTable($wbId, ['name' => 'People', 'expected_version' => $v()], $u['id'], $this->db)['table'];
        sheetsUpdateWorkbook($wbId, ['title' => 'Deals 2027', 'expected_version' => $v()], $u['id'], $this->db);

        $cmp = sheetsHistoryCompare($wbId, $a, $v(), $this->db);
        $texts = array_column($cmp['diff']['lines'], 'text');
        foreach ([
            'Title: Deals → Deals 2027',
            'Status: Text → Select',
            '− column Notes',
            'column Amount renamed to Value',
            'Calc formula: = [Amount] * 2 → = [Value] * 3',
            '+ column Done (Checkbox)',
            '− table Notes (3 rows)',
            'table Old name renamed to Contacts',
            '+ table People (0 rows)',
        ] as $want) {
            $this->assertContains($want, $texts);
        }
        $this->assertSame(0, preg_match('/\[#\d+\]/', implode("\n", $texts)), 'formulas always by name');
        $this->assertSame(['table' => null, 'kind' => 'title'], array_intersect_key($cmp['diff']['lines'][0], ['table' => 1, 'kind' => 1]), 'title first');
        $sum = $cmp['diff']['summary'];
        $this->assertTrue($sum['title_changed']);
        $this->assertSame([1, 1, 1, 1, 1, 1, 1, 1], [$sum['columns_added'], $sum['columns_deleted'], $sum['columns_renamed'], $sum['columns_retyped'],
            $sum['formulas_changed'], $sum['tables_added'], $sum['tables_deleted'], $sum['tables_renamed']]);
        $this->assertSame('1 column added · 1 column deleted · 1 column renamed · 1 column type changed · 1 formula changed · 1 table added · 1 table deleted · 1 table renamed · title changed', $cmp['summary_text']);

        // Group order: Workbook (title), then tables in table order; a deleted table keeps its position.
        $groups = array_values(array_unique(array_map(static fn(array $l): string => $l['table'] ?? 'Workbook', $cmp['diff']['lines'])));
        $this->assertSame(['Workbook', 'Table 1', 'Notes', 'Contacts', 'People'], $groups);
        $html = sheetsRenderDiffTable($cmp['diff']);
        $this->assertSame(5, substr_count($html, '<tbody>'));
        $this->assertStringContainsString('<td class="sheet-diff__rowname"><span class="sheet-diff__what">type</span></td><td class="sheet-diff__col">Status</td>', $html);
        $this->assertStringContainsString('<span class="sheet-diff__what">renamed</span>', $html);
        $this->assertStringContainsString('<span class="sheet-diff__what">formula</span>', $html);
        $this->assertStringContainsString('<span class="sheet-diff__what">title</span>', $html);
        $this->assertStringContainsString('<span aria-hidden="true">−</span> table Notes (3 rows)</td><td class="sheet-diff__add"></td>', str_replace('<span class="sheet-diff__glyph" aria-hidden="true">', '<span aria-hidden="true">', $html));

        // Reverse direction (A newer than B) works too: old side = A.
        $back = sheetsHistoryCompare($wbId, $v(), $a, $this->db);
        $this->assertTrue($back['a_live']);
        $this->assertContains('Status: Select → Text', array_column($back['diff']['lines'], 'text'));
        $this->assertContains('+ table Notes (3 rows)', array_column($back['diff']['lines'], 'text'));

        $this->assertNotNull($added);
        $this->expectException(SheetsNotFoundException::class);
        sheetsHistoryCompare($wbId, 999, $v(), $this->db);
    }

    public function testValuesFormulasEmptiesAndSummaryText(): void
    {
        $cols = [
            ['id' => 1, 'name' => 'Name', 'col_type' => 'text', 'sort_order' => 1],
            ['id' => 2, 'name' => 'Ok', 'col_type' => 'checkbox', 'sort_order' => 2],
            ['id' => 3, 'name' => 'Due', 'col_type' => 'date', 'sort_order' => 3],
            ['id' => 4, 'name' => 'F', 'col_type' => 'number', 'sort_order' => 4, 'formula' => 'garbage ((('],
            ['id' => 5, 'name' => 'G', 'col_type' => 'number', 'sort_order' => 5, 'formula' => null],
        ];
        $old = ['workbook' => ['title' => 'W'], 'tables' => [['id' => 1, 'name' => 'T <b>', 'sort_order' => 1, 'columns' => $cols,
            'rows' => [['id' => 9, 'sort_order' => 1, 'cells' => [1 => '<x>', 2 => '', 3 => '2026-01-02', 4 => '1']]]]]];
        $new = $old;
        $new['tables'][0]['columns'][4]['formula'] = '= [#1] & "!"';
        $new['tables'][0]['rows'][0]['cells'] = [1 => '<x>', 2 => '1', 3 => '', 4 => '1'];
        $diff = sheetsDiffSnapshots($old, $new);
        $by = array_column($diff['lines'], null, 'column');
        $this->assertSame(['FALSE', 'TRUE'], [$by['Ok']['before'], $by['Ok']['after']], 'checkbox TRUE/FALSE, "" = FALSE');
        $this->assertSame(['2026-01-02', ''], [$by['Due']['before'], $by['Due']['after']], 'dates as stored ISO');
        $this->assertSame(['no formula', '= [Name] & "!"'], [$by['G']['before'], $by['G']['after']], 'refs by name, never [#1]');
        $this->assertArrayNotHasKey('F', $by, 'unchanged (unparseable) formula is not a change');
        $this->assertSame('(formula)', sheetsHistoryFormulaText('garbage (((', [], []));
        $this->assertSame('(formula)', sheetsHistoryFormulaText('= [#77] + 1', [], []), 'an unresolvable ref never shows [#77]');
        $this->assertSame('= [Gone] + 1', sheetsHistoryFormulaText('= [#77] + 1', [], [77 => ['id' => 77, 'name' => 'Gone']]), 'other side names a deleted column');
        $this->assertNull(sheetsHistoryFormulaText('  ', [], []));
        $this->assertSame('Select', sheetsHistoryTypeLabel('single_select'));
        $this->assertSame('Text', sheetsHistoryTypeLabel('weird'));
        $this->assertSame('', sheetsHistoryCellText(['col_type' => 'text'], ['array']));

        $html = sheetsRenderDiffTable($diff);
        $this->assertStringContainsString('T &lt;b&gt;', $html);
        $this->assertStringNotContainsString('<b>', $html);
        $this->assertStringContainsString('<span class="sheet-diff__glyph" aria-hidden="true">+</span> <span class="sheet-diff__empty">(empty)</span>', $html);
        $this->assertStringContainsString('= [Name] &amp; &quot;!&quot;', $html);
        $this->assertSame('', sheetsRenderDiffTable(['lines' => []]));
        $this->assertSame('', sheetsRenderDiffTable($diff, 0));
        $this->assertStringContainsString('sheet-diff--clamped" data-lines="1"', sheetsRenderDiffTable($diff, 1));

        // Summary text: non-zero parts only, singular/plural, "No changes".
        $this->assertSame('No changes', sheetsDiffSummaryText([]));
        $this->assertSame('No changes', sheetsDiffSummaryText(sheetsDiffSnapshots($old, $old)['summary']));
        $this->assertSame('1 row added · 2 rows deleted · 1 cell changed · 2 column types changed · 2 formulas changed · 3 tables added',
            sheetsDiffSummaryText(['rows_added' => 1, 'rows_deleted' => 2, 'cells_changed' => 1, 'columns_retyped' => 2, 'formulas_changed' => 2, 'tables_added' => 3]));
        $this->assertSame('3 rows added · 12 cells changed · 1 column renamed · 1 table deleted',
            sheetsDiffSummaryText(['rows_added' => 3, 'cells_changed' => 12, 'columns_renamed' => 1, 'tables_deleted' => 1]));
        $this->assertSame('Title changed', sheetsDiffSummaryText(['title_changed' => true]));
        $this->assertSame('2 columns added · 2 columns deleted · 2 columns renamed · 2 tables deleted · 2 tables renamed',
            sheetsDiffSummaryText(['columns_added' => 2, 'columns_deleted' => 2, 'columns_renamed' => 2, 'tables_deleted' => 2, 'tables_renamed' => 2]));

        // Garbage input never fatals.
        $this->assertSame([], sheetsDiffSnapshots([], ['tables' => 'x'])['lines']);
        $this->assertSame([], sheetsHistoryById([1, null, ['no' => 'id']]));
    }

    public function testCurrentSideIsLiveAndOtherSidesAreStoredRevisions(): void
    {
        $u = $this->user();
        $made = sheetsCreateWorkbookForUi($u['id'], 'Live', $this->db);
        $wbId = $made['workbook']['id'];
        $this->setCells($made['row']['id'], ['name' => 'Typed after v1'], $u['id']); // row edit: no revision cut
        $this->assertSame(1, $this->version($wbId));
        $live = sheetsHistorySnapshot($wbId, 1, 1, $this->db);
        $this->assertSame('Typed after v1', $live['tables'][0]['rows'][0]['cells'][$made['column']['id']]);
        $stored = sheetsHistorySnapshot($wbId, 1, 2, $this->db);
        $this->assertSame('', $stored['tables'][0]['rows'][0]['cells'][$made['column']['id']]);
        $this->assertSame('No changes', sheetsHistoryCompare($wbId, 1, 1, $this->db)['summary_text']);
    }

    // ------------------------------------------------------------ fragments (drawer History tab)

    public function testListFragment(): void
    {
        $u = $this->user();
        $this->signIn($u);
        $bot = $this->agent();
        $s = $this->scenario($u);
        // An agent-authored revision.
        $this->snapshot($s['wb'], $bot['id'], 'Accepted Scout\'s proposal');
        $current = $this->version($s['wb']);

        [$html, $r] = $this->page('admin/history.php', 'GET', ['wb' => (string)$s['wb'], 'fragment' => 'list']);
        $this->assertNull($r);
        $this->assertStringNotContainsString('<html', $html);
        $this->assertStringNotContainsString('<main', $html);
        $this->assertStringStartsWith('<ol class="sheet-history-list" data-workbook-id="' . $s['wb'] . '" data-current-version="' . $current . '">', $html);
        preg_match_all('/data-version="(\d+)"/', $html, $m);
        $this->assertSame(array_map('strval', range($current, 1)), $m[1], 'newest first, every revision');
        $this->assertMatchesRegularExpression('~<a class="sheet-history-item__link" href="/admin/history.php\?wb=' . $s['wb'] . '&amp;a=' . $current . '&amp;b=' . $current
            . '" data-version="' . $current . '" data-current="1" aria-current="true"><span class="sheet-history-item__meta">v' . $current . ' · Scout · <time[^>]*>just now</time></span>'
            . '<span class="sheet-agent-chip">Agent</span> <span class="badge sheet-badge-current">Current</span>'
            . '<span class="sheet-history-item__summary sheet-muted">“Accepted Scout&#039;s proposal”</span></a>~u', $html);
        $this->assertMatchesRegularExpression('#data-version="' . $s['a'] . '"><span class="sheet-history-item__meta">v' . $s['a'] . ' · You · <time#u', $html);
        $this->assertStringContainsString('“Checkpoint”', $html);
        $this->assertSame(1, substr_count($html, 'sheet-badge-current'));
        $this->assertSame(1, substr_count($html, 'sheet-agent-chip'));

        // Unknown workbook -> 404 fragment, still no shell.
        [$html] = $this->page('admin/history.php', 'GET', ['wb' => '999', 'fragment' => 'list']);
        $this->assertSame(404, $GLOBALS['__sheets_page_status']);
        $this->assertStringNotContainsString('<html', $html);
        $this->assertStringContainsString('That workbook does not exist.', $html);

        // Fragments still require a signed-in human.
        $_SESSION = [];
        [, $r] = $this->page('admin/history.php', 'GET', ['wb' => (string)$s['wb'], 'fragment' => 'list']);
        $this->assertStringStartsWith('/admin/login.php?next=', $r->location);
    }

    public function testDiffFragmentClampsAt24WithFullDiffAndRestore(): void
    {
        $u = $this->user();
        $this->signIn($u);
        $made = sheetsCreateWorkbookForUi($u['id'], 'Big', $this->db);
        $wbId = $made['workbook']['id'];
        $a = $this->version($wbId);
        for ($i = 1; $i <= 20; $i++) {
            sheetsCreateRow($made['table']['id'], ['cells' => ['name' => "Row name $i"]], $u['id'], $this->db);
        }
        $current = $this->snapshot($wbId, $u['id']);
        $this->assertGreaterThan(24, count(sheetsHistoryCompare($wbId, $a, $current, $this->db)['diff']['lines']));

        [$html, $r] = $this->page('admin/history.php', 'GET', ['wb' => (string)$wbId, 'fragment' => 'diff', 'a' => (string)$a]);
        $this->assertNull($r);
        $this->assertStringNotContainsString('<html', $html);
        $this->assertStringNotContainsString('id="sheet-main"', $html);
        $this->assertStringContainsString('<div class="sheet-history-diff" data-workbook-id="' . $wbId . '" data-a="' . $a . '" data-b="' . $current . '">', $html);
        $this->assertStringContainsString('<p class="sheet-diff-summary" data-diff-summary>20 rows added</p>', $html);
        $this->assertSame(24, substr_count($html, 'class="sheet-diff__row"'), 'clamped at 24 lines');
        $this->assertStringContainsString('data-lines="24"', $html);
        $this->assertStringContainsString('<a class="sheet-diff-full" href="/admin/history.php?wb=' . $wbId . '&amp;a=' . $a . '&amp;b=' . $current . '" data-full-diff><span aria-hidden="true">⤢</span> Full diff</a>', $html);
        $this->assertStringContainsString('<button type="submit" class="btn btn-outline-secondary btn-sm" data-restore-version="' . $a . '">Restore as v' . ($current + 1) . '</button>', $html);
        $this->assertStringContainsString('<input type="hidden" name="return" value="workbook">', $html);
        $this->assertStringNotContainsString('data-confirm', $html, 'restore has no confirm');
        $this->assertStringNotContainsString('table_id', $html, 'whole-workbook restore only');

        // a = current: no restore; diff of current vs current is "No changes" without a table.
        [$html] = $this->page('admin/history.php', 'GET', ['wb' => (string)$wbId, 'fragment' => 'diff', 'a' => (string)$current]);
        $this->assertStringContainsString('data-diff-summary>No changes</p>', $html);
        $this->assertStringNotContainsString('sheet-diff"', $html);
        $this->assertStringNotContainsString('Restore as', $html);
        $this->assertStringContainsString('Full diff', $html);

        // Unknown / missing version -> 404 fragment.
        [$html] = $this->page('admin/history.php', 'GET', ['wb' => (string)$wbId, 'fragment' => 'diff', 'a' => '77']);
        $this->assertSame(404, $GLOBALS['__sheets_page_status']);
        $this->assertStringContainsString('That version does not exist.', $html);
        [$html] = $this->page('admin/history.php', 'GET', ['wb' => (string)$wbId, 'fragment' => 'diff']);
        $this->assertSame(404, $GLOBALS['__sheets_page_status']);

        // Trashed: still viewable, but no restore.
        sheetsTrashWorkbook($wbId, $u['id'], null, $this->db);
        [$html] = $this->page('admin/history.php', 'GET', ['wb' => (string)$wbId, 'fragment' => 'diff', 'a' => (string)$a]);
        $this->assertStringContainsString('20 rows added', $html);
        $this->assertStringNotContainsString('Restore as', $html);
    }

    // ------------------------------------------------------------ history.php

    public function testHistoryPageRendersPickerDiffAndRestore(): void
    {
        $u = $this->user();
        $this->signIn($u);
        $s = $this->scenario($u);
        $current = $this->version($s['wb']);

        // Defaults: b = current, a = the version before it.
        [$html, $r] = $this->page('admin/history.php', 'GET', ['wb' => $s['wb']]);
        $this->assertNull($r);
        $this->assertStringContainsString('data-sheet-mode="grid" data-sheet-page="history"', $html);
        $ctx = $this->contextFrom($html);
        $this->assertSame(['history', $s['wb'], $current], [$ctx['page'], $ctx['workbook_id'], $ctx['workbook_version']]);
        $this->assertStringContainsString('<form method="get" action="/admin/history.php" id="sheet-history-pick"', $html);
        $this->assertSame($current, substr_count($html, 'type="radio" name="a"'));
        $this->assertSame($current, substr_count($html, 'type="radio" name="b"'));
        $this->assertStringContainsString('name="a" value="' . ($current - 1) . '" aria-label="Compare from v' . ($current - 1) . '" checked>', $html);
        $this->assertStringContainsString('name="b" value="' . $current . '" aria-label="Compare to v' . $current . '" checked>', $html);
        foreach (['>A</th>', '>B</th>', '>#</th>', '>Who</th>', '>When</th>', '>Summary</th>', '>Current</th>'] as $th) {
            $this->assertStringContainsString($th, $html);
        }
        $this->assertSame(1, substr_count($html, 'sheet-badge-current'));
        $this->assertStringContainsString('<script src="/assets/js/history.js?v=', $html);
        $this->assertDoesNotMatchRegularExpression('#<script>#', $html);
        $this->assertStringContainsString('table class="table sheet-diff"', $html);
        $this->assertStringContainsString('sheet-diff-wrap--full', $html);
        $this->assertStringContainsString('Restore as v' . ($current + 1), $html);
        $this->assertStringContainsString('class="btn btn-primary" data-restore-version="' . ($current - 1) . '"', $html);

        // a = the older checkpoint: rows named as of A, unclamped.
        [$html] = $this->page('admin/history.php', 'GET', ['wb' => $s['wb'], 'a' => (string)$s['a'], 'b' => (string)$current]);
        $this->assertStringContainsString('<td class="sheet-diff__rowname">Acme</td><td class="sheet-diff__col">Name</td>', $html);
        $this->assertStringNotContainsString('<td class="sheet-diff__rowname">Acme Corp</td>', $html);
        $this->assertStringContainsString('2 rows added · 1 row deleted · 3 cells changed · 1 column added', $html);
        $this->assertStringContainsString('v' . $s['a'] . ' → v' . $current . ' (current)', $html);

        // a = current -> no Restore.
        [$html] = $this->page('admin/history.php', 'GET', ['wb' => $s['wb'], 'a' => (string)$current, 'b' => (string)$current]);
        $this->assertStringNotContainsString('Restore as', $html);
        $this->assertStringContainsString('data-diff-summary>No changes</p>', $html);

        // Unknown versions / workbooks -> 404 inside the shell.
        [$html] = $this->page('admin/history.php', 'GET', ['wb' => $s['wb'], 'a' => '500']);
        $this->assertSame(404, $GLOBALS['__sheets_page_status']);
        $this->assertStringContainsString('That version does not exist.', $html);
        [$html] = $this->page('admin/history.php', 'GET', ['wb' => '424242']);
        $this->assertSame(404, $GLOBALS['__sheets_page_status']);
        $this->assertStringContainsString('That workbook does not exist.', $html);
        [$html] = $this->page('admin/history.php', 'GET', []);
        $this->assertSame(404, $GLOBALS['__sheets_page_status']);

        // A single-revision workbook: a = b = v1, nothing to restore.
        $solo = sheetsCreateWorkbookForUi($u['id'], 'Solo', $this->db)['workbook'];
        [$html] = $this->page('admin/history.php', 'GET', ['wb' => $solo['id']]);
        $this->assertStringContainsString('name="a" value="1" aria-label="Compare from v1" checked>', $html);
        $this->assertStringNotContainsString('Restore as', $html);

        // Trashed workbooks are read-only here.
        sheetsTrashWorkbook($s['wb'], $u['id'], null, $this->db);
        [$html] = $this->page('admin/history.php', 'GET', ['wb' => $s['wb'], 'a' => (string)$s['a']]);
        $this->assertStringContainsString('In Trash (read-only)', $html);
        $this->assertStringNotContainsString('Restore as', $html);
    }

    public function testPostRestoreRestoresWholeWorkbookWithUndo(): void
    {
        $u = $this->user();
        $this->signIn($u);
        $s = $this->scenario($u);
        $extra = sheetsCreateTable($s['wb'], ['name' => 'Extra', 'expected_version' => $this->version($s['wb'])], $u['id'], $this->db)['table'];
        $before = $this->version($s['wb']);

        [, $r] = $this->post('admin/history.php', ['action' => 'restore', 'wb' => (string)$s['wb'], 'version' => (string)$s['a'], 'return' => 'history']);
        $this->assertSame(303, $r->status);
        $this->assertSame('/admin/history.php?wb=' . $s['wb'], $r->location);
        $after = $this->version($s['wb']);
        $this->assertGreaterThan($before, $after, 'restore creates a new version');
        $this->assertSame(["Restored v{$s['a']} as v$after"], $this->flashes());
        $flash = $_SESSION['sheets_flash'][0];
        $this->assertSame('success', $flash['type']);
        $this->assertSame('/admin/history.php', $flash['undo']['action']);
        $this->assertSame(['action' => 'restore', 'wb' => $s['wb'], 'version' => $before, 'expected_version' => $after, 'return' => 'history'], $flash['undo']['fields'],
            'Undo restores the pre-restore state');

        // Whole workbook: both tables are back to A (Extra gone, Acme back, Beta back, Weighted gone).
        $live = sheetsBuildWorkbookSnapshot($s['wb'], $this->db);
        $this->assertSame(['Table 1'], array_column($live['tables'], 'name'));
        $this->assertNull(sheetsGetTable($extra['id'], $this->db));
        $this->assertSame('No changes', sheetsDiffSummaryText(sheetsDiffSnapshots(sheetsGetRevision($s['wb'], $s['a'], true, $this->db)['snapshot'], $live)['summary']));

        // Undo (posting exactly the toast's fields) brings back the pre-restore state.
        unset($_SESSION['sheets_flash']);
        [, $r] = $this->post('admin/history.php', array_map('strval', $flash['undo']['fields']));
        $this->assertSame('/admin/history.php?wb=' . $s['wb'], $r->location);
        $this->assertStringStartsWith("Restored v$before as v", $this->flashes()[0]);
        $names = array_column(sheetsBuildWorkbookSnapshot($s['wb'], $this->db)['tables'], 'name');
        $this->assertSame(['Table 1', 'Extra'], $names);

        // return=workbook (drawer) -> back to the workbook page.
        unset($_SESSION['sheets_flash']);
        [, $r] = $this->post('admin/history.php', ['action' => 'restore', 'wb' => (string)$s['wb'], 'version' => (string)$s['a'], 'return' => 'workbook',
            'expected_version' => (string)$this->version($s['wb'])]);
        $this->assertSame('/admin/workbook.php?id=' . $s['wb'], $r->location);
        $this->assertSame('workbook', $_SESSION['sheets_flash'][0]['undo']['fields']['return']);

        // Stale expected_version -> danger flash, nothing restored.
        unset($_SESSION['sheets_flash']);
        $v = $this->version($s['wb']);
        [, $r] = $this->post('admin/history.php', ['action' => 'restore', 'wb' => (string)$s['wb'], 'version' => '1', 'expected_version' => '1']);
        $this->assertSame('/admin/history.php?wb=' . $s['wb'], $r->location);
        $this->assertSame('danger', $_SESSION['sheets_flash'][0]['type']);
        $this->assertSame($v, $this->version($s['wb']));

        // Unknown version, missing version, unknown action -> danger flash.
        foreach ([['version' => '999'], [], ['version' => '1', 'action' => 'purge']] as $extraPost) {
            unset($_SESSION['sheets_flash']);
            $this->post('admin/history.php', $extraPost + ['action' => 'restore', 'wb' => (string)$s['wb']]);
            $this->assertSame('danger', $_SESSION['sheets_flash'][0]['type'], json_encode($extraPost));
        }
        $this->assertSame($v, $this->version($s['wb']));

        // Trashed -> refused.
        sheetsTrashWorkbook($s['wb'], $u['id'], null, $this->db);
        unset($_SESSION['sheets_flash']);
        $this->post('admin/history.php', ['action' => 'restore', 'wb' => (string)$s['wb'], 'version' => (string)$s['a']]);
        $this->assertSame('danger', $_SESSION['sheets_flash'][0]['type']);
    }

    public function testRestoreAfterRowEditsUndoesToTheBeforeRestoreRevision(): void
    {
        $u = $this->user();
        $this->signIn($u);
        $made = sheetsCreateWorkbookForUi($u['id'], 'Edits', $this->db);
        $wbId = $made['workbook']['id'];
        $this->setCells($made['row']['id'], ['name' => 'Kept'], $u['id']);
        $a = $this->snapshot($wbId, $u['id']);
        sheetsCreateTable($wbId, ['name' => 'Later', 'expected_version' => $this->version($wbId)], $u['id'], $this->db);
        $this->setCells($made['row']['id'], ['name' => 'Unsaved typing'], $u['id']); // row write after the latest revision
        $before = $this->version($wbId);

        [, $r] = $this->post('admin/history.php', ['action' => 'restore', 'wb' => (string)$wbId, 'version' => (string)$a]);
        $this->assertSame('/admin/history.php?wb=' . $wbId, $r->location);
        $flash = $_SESSION['sheets_flash'][0];
        $this->assertSame('success', $flash['type'], $flash['message']);
        $undoVersion = (int)$flash['undo']['fields']['version'];
        $rev = sheetsGetRevision($wbId, $undoVersion, true, $this->db);
        $this->assertNotNull($rev);
        // The Undo target holds the pre-restore state, including the unsaved row edit.
        $this->assertSame('Unsaved typing', $rev['snapshot']['tables'][0]['rows'][0]['cells'][$made['column']['id']]);
        $this->assertSame(['Table 1', 'Later'], array_column($rev['snapshot']['tables'], 'name'));
        $this->assertGreaterThanOrEqual($before, $undoVersion);
        $this->assertSame('Kept', sheetsBuildWorkbookSnapshot($wbId, $this->db)['tables'][0]['rows'][0]['cells'][$made['column']['id']]);
    }

    public function testPostRestoreRefusesBadCsrf(): void
    {
        $u = $this->user();
        $this->signIn($u);
        $s = $this->scenario($u);
        $v = $this->version($s['wb']);
        [, $r] = $this->page('admin/history.php', 'POST', [], ['csrf_token' => 'forged', 'action' => 'restore', 'wb' => (string)$s['wb'], 'version' => (string)$s['a']]);
        $this->assertSame(303, $r->status);
        $this->assertSame('/admin/history.php?wb=' . $s['wb'], $r->location);
        $this->assertSame(['Your session expired. Please try again.'], $this->flashes());
        $this->assertSame($v, $this->version($s['wb']), 'nothing restored');
        $this->assertCount($v, sheetsListRevisions($s['wb'], 200, 0, $this->db));
    }
}
