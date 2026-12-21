<?php
declare(strict_types=1);

namespace SanctumSheets\Tests\Unit;

use PDO;
use SanctumSheets\Tests\TestCase;

final class CsvTest extends TestCase
{
    private PDO $db;
    private array $alice;
    private array $wb;
    private int $tid;
    /** @var array<string,array> slug => column */
    private array $cols = [];

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['__sheets_test_mode'] = true;
        $_GET = [];
        $_POST = [];
        $_FILES = [];
        require_once __DIR__ . '/../../../public/includes/csv.php';
        $this->db = $this->memDb();
        $GLOBALS['__sheets_db'] = $this->db;
        $this->alice = sheetsCreateUser(['username' => 'alice', 'email' => 'alice@example.com', 'password' => 'password-123'], $this->db);

        // Workbook "Pipeline" / table "Deals": Name, Amount, Stage (Lead|Won), Done, Close, Double (= [Amount] * 2).
        $this->wb = sheetsCreateWorkbook(['title' => 'Pipeline'], $this->alice['id'], $this->db);
        $this->tid = sheetsCreateTable($this->wb['id'], ['name' => 'Deals', 'expected_version' => 1], $this->alice['id'], $this->db)['table']['id'];
        $v = 2;
        foreach ([
            ['name' => 'Name'],
            ['name' => 'Amount', 'col_type' => 'number'],
            ['name' => 'Stage', 'col_type' => 'single_select', 'options' => [['label' => 'Lead', 'slot' => 1], ['label' => 'Won', 'slot' => 4]]],
            ['name' => 'Done', 'col_type' => 'checkbox'],
            ['name' => 'Close', 'col_type' => 'date'],
            ['name' => 'Double', 'col_type' => 'number', 'formula' => '= [Amount] * 2'],
        ] as $def) {
            $out = sheetsCreateColumn($this->tid, $def + ['expected_version' => $v], $this->alice['id'], $this->db);
            $v = $out['workbook']['version'];
            $this->cols[$out['column']['slug']] = $out['column'];
        }
        $this->wb = sheetsRequireWorkbook($this->wb['id'], false, $this->db);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__sheets_test_mode'], $GLOBALS['__sheets_raw_body']);
        $_GET = [];
        $_POST = [];
        $_FILES = [];
        parent::tearDown();
    }

    private function throws(string $class, callable $fn): \Throwable
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            $this->assertInstanceOf($class, $e, $e->getMessage());
            return $e;
        }
        $this->fail("expected $class");
    }

    private function code(callable $fn, string $code, int $status = 400): \SheetsDomainException
    {
        $e = $this->throws(\SheetsDomainException::class, $fn);
        $this->assertSame($code, $e->errorCode, $e->getMessage());
        if ($e instanceof \SheetsValidationException) {
            $this->assertSame($status, $e->status);
        }
        return $e;
    }

    private function preview(string $csv, array $extra = []): array
    {
        return sheetsCsvPreview(['csv' => $csv] + $extra, $this->db);
    }

    private function import(array $in): array
    {
        return sheetsImportCsv($in, $this->alice, $this->db);
    }

    private function n(string $sql): int
    {
        return (int)$this->db->query($sql)->fetchColumn();
    }

    /** @return list<array<string,string>> rows as slug => value */
    private function rows(int $tableId): array
    {
        $bySlug = array_column(sheetsListColumns($tableId, $this->db), 'slug', 'id');
        $out = [];
        foreach (sheetsListRows($tableId, ['limit' => PHP_INT_MAX], $this->db) as $r) {
            $row = [];
            foreach ($r['cells'] as $id => $v) {
                $row[$bySlug[$id]] = $v;
            }
            $out[] = $row;
        }
        return $out;
    }

    private function bySlug(array $columns): array
    {
        return array_column($columns, null, 'slug');
    }

    // ------------------------------------------------------------ parse / detect / preview

    public function testPreviewDetectsEveryTypeAndNeverWrites(): void
    {
        $before = $this->n('SELECT COUNT(*) FROM sheet_revisions') . '/' . $this->n('SELECT COUNT(*) FROM sheet_tables');
        $lines = ['Name,Amount,Close,Done,Stage,Calc,Empty,Note'];
        for ($i = 1; $i <= 25; $i++) {
            $lines[] = implode(',', [
                "Person $i",
                $i === 1 ? '"1,234.5"' : ($i === 2 ? '-3' : (string)$i),
                sprintf('2026-01-%02d', $i),
                ['yes', 'No', 'x', '✓', '0', 'TRUE', 'false', '1'][$i % 8],
                ['Lead', 'Won', 'Lost'][$i % 3],
                $i === 3 ? '=SUM(A1:A3)' : 'Lead',
                '',
                'n' . ($i % 20),
            ]);
        }
        $p = $this->preview(implode("\n", $lines) . "\n", ['filename' => 'deals.csv']);
        $cols = array_column($p['columns'], null, 'header');
        $this->assertSame('text', $cols['Name']['type'], '25 distinct values is text');
        $this->assertSame('number', $cols['Amount']['type']);
        $this->assertSame('date', $cols['Close']['type']);
        $this->assertSame('checkbox', $cols['Done']['type']);
        $this->assertSame('single_select', $cols['Stage']['type']);
        $this->assertSame([['label' => 'Won', 'slot' => 1], ['label' => 'Lost', 'slot' => 2], ['label' => 'Lead', 'slot' => 3]], $cols['Stage']['options']);
        $this->assertSame('text', $cols['Calc']['type'], 'a column holding "=..." is text, never a formula');
        $this->assertSame('text', $cols['Empty']['type']);
        $this->assertTrue($cols['Empty']['skip_suggested']);
        $this->assertSame('single_select', $cols['Note']['type'], 'exactly 20 distinct values is still a select');
        $this->assertCount(20, $cols['Note']['options']);
        $this->assertSame(2, $cols['Note']['options'][19]['slot'] , 'slots cycle 1..6 in order of first appearance');
        $this->assertSame([6], $p['issues']['skip_suggested']);
        $this->assertSame(0, $p['issues']['invalid_values']);
        $this->assertSame(25, $p['row_count']);
        $this->assertCount(20, $p['rows']);
        $this->assertSame(['Person 1', '1,234.5', '2026-01-01', 'No', 'Won', 'Lead', '', 'n1'], $p['rows'][0]);
        $this->assertSame(',', $p['delimiter']);
        $this->assertSame('utf-8', $p['encoding']);
        $this->assertFalse($p['windows_1252']);
        $this->assertNull($p['encoding_note']);
        $this->assertFalse($p['ambiguous_dates']);
        $this->assertTrue($p['can_import']);
        $this->assertSame('workbook', $p['mode']);
        $this->assertSame('deals.csv', $p['filename']);
        $this->assertArrayNotHasKey('column', $p['columns'][0]);
        $after = $this->n('SELECT COUNT(*) FROM sheet_revisions') . '/' . $this->n('SELECT COUNT(*) FROM sheet_tables');
        $this->assertSame($before, $after, 'preview never writes');
    }

    public function testDetectionEdgeCases(): void
    {
        $this->assertSame('checkbox', sheetsCsvDetectColumn(['1', '0', '', '1'])['type'], '1/0 only is checkbox');
        $this->assertSame('number', sheetsCsvDetectColumn(['1', '0', '5'])['type']);
        $this->assertSame('number', sheetsCsvDetectColumn(['12,000.50', '.5', '+7'])['type']);
        $this->assertSame('date', sheetsCsvDetectColumn(['2026-02-28', '13/04/2026'])['type']);
        $this->assertSame('single_select', sheetsCsvDetectColumn(['2026-02-30'])['type'], 'an impossible ISO date is not a date');
        $this->assertSame('text', sheetsCsvDetectColumn([str_repeat('a', 101)])['type'], 'labels over 100 chars cannot be options');
        $this->assertSame('text', sheetsCsvDetectColumn(array_map(static fn(int $i): string => "v$i", range(1, 21)))['type']);
        $this->assertSame(['type' => 'text', 'options' => [], 'empty' => true], sheetsCsvDetectColumn(['', '  ']));
        $this->assertSame('1234.5', sheetsCsvNumber(' 1,234.5 '));
        $this->assertNull(sheetsCsvNumber('1,23'));
        $this->assertNull(sheetsCsvNumber('12 apples'));
        $this->assertNull(sheetsCsvNumber('1' . str_repeat(',000', 22)), 'over 64 digits');
        $this->assertSame('1', sheetsCsvCheckbox('✓'));
        $this->assertSame('0', sheetsCsvCheckbox(' NO '));
        $this->assertNull(sheetsCsvCheckbox('maybe'));
        $this->assertNull(sheetsCsvSlashDate('2026-03-04'));
        $this->assertSame(['mdy' => null, 'dmy' => '2026-04-13'], sheetsCsvSlashDate('13.04.2026'));
        $this->assertCount(100, sheetsCsvSelectOptions(array_map(static fn(int $i): string => "o$i", range(1, 150))), 'capped at SHEETS_MAX_SELECT_OPTIONS');
        $this->assertSame('1 value isn\'t a date — it\'ll be left blank', sheetsCsvIssueText('date', 1));
        $this->assertSame('3 values aren\'t options — they\'ll be left blank', sheetsCsvIssueText('single_select', 3));
    }

    public function testParserRfc4180AndDelimiters(): void
    {
        $p = $this->preview("Name,Note\r\n\"Acme, Inc\",\"She said \"\"hi\"\"\"\r\n\r\n\"multi\nline\",x\rLast,\n");
        $this->assertSame(['Name', 'Note'], $p['headers']);
        $this->assertSame([['Acme, Inc', 'She said "hi"'], ["multi\nline", 'x'], ['Last', '']], $p['rows']);

        $this->assertSame('tab', $this->preview("a\tb\tc;d\n1\t2\n")['delimiter']);
        $this->assertSame(';', $this->preview("a;b;c\n1;2;3\n")['delimiter']);
        $this->assertSame(',', $this->preview("\"a;b\",c\n1,2\n")['delimiter'], 'delimiters inside quotes are not counted');
        $this->assertSame(',', $this->preview("single\nvalue\n")['delimiter']);
        $forced = $this->preview("a;b\n1;2\n", ['delimiter' => 'tab']);
        $this->assertSame(['a;b'], $forced['headers']);
        $this->assertSame([['1', '2']], $this->preview("a\tb\n1\t2\n", ['delimiter' => "\t"])['rows']);
        $this->assertSame([['1', '2']], $this->preview("a;b\n1;2\n", ['delimiter' => 'semicolon'])['rows']);
        $this->code(fn() => $this->preview("a\n1\n", ['delimiter' => '|']), 'validation.invalid_delimiter');

        // No trailing newline: last field, trailing delimiter, quoted last field.
        $this->assertSame([['1', '']], $this->preview("a,b\n1,")['rows']);
        $this->assertSame([['1', 'x']], $this->preview("a,b\n1,\"x\"")['rows']);
        $this->assertSame([['line' => 1, 'cells' => ['1']]], sheetsCsvParse('1', ','));
        // Stray quotes are literal inside unquoted fields; text after a closing quote is kept.
        $this->assertSame([['5" pipe', 'ab']], $this->preview("a,b\n5\" pipe,\"a\"b\n")['rows']);
        // Ragged rows are padded; extra cells get generated names; blank header cells are named by position.
        $r = $this->preview("Name,\nA\nB,c,d,\n");
        $this->assertSame(['Name', 'Column 2', 'Column 3', 'Column 4'], $r['headers']);
        $this->assertSame([['A', '', '', ''], ['B', 'c', 'd', '']], $r['rows']);
        // No header row.
        $n = $this->preview("x,1\ny,2\n", ['first_row_is_column_names' => 'false']);
        $this->assertSame(['Column 1', 'Column 2'], $n['headers']);
        $this->assertSame(2, $n['row_count']);
        $this->assertFalse($n['first_row_is_column_names']);
        $this->assertTrue($this->preview("x\n1\n", ['first_row_is_column_names' => null])['first_row_is_column_names']);
    }

    public function testEncodingDetectionAndWindows1252Fallback(): void
    {
        $p = sheetsCsvPreview(['csv_base64' => base64_encode("Name,City\nZo\xEB,Caf\xE9 \x80\n")], $this->db);
        $this->assertSame('windows-1252', $p['encoding']);
        $this->assertTrue($p['windows_1252']);
        $this->assertSame('Read as Windows-1252', $p['encoding_note']);
        $this->assertSame([['Zoë', 'Café €']], $p['rows']);

        $bom = $this->preview("\xEF\xBB\xBFName\nÅsa\n");
        $this->assertSame('utf-8-bom', $bom['encoding']);
        $this->assertSame(['Name'], $bom['headers'], 'the BOM is not part of the first header');
        $this->assertSame('utf-8', $this->preview("Name\nÅsa\n", ['encoding' => 'UTF-8'])['encoding']);
        $this->assertSame([['Ã…sa']], $this->preview("Name\nÅsa\n", ['encoding' => 'windows-1252'])['rows'], 'an explicit encoding wins');

        $this->code(fn() => sheetsCsvPreview(['csv_base64' => base64_encode("a\n\xE9\n"), 'encoding' => 'utf-8'], $this->db), 'csv.invalid_encoding');
        $this->code(fn() => $this->preview("a\n1\n", ['encoding' => 'latin-9']), 'validation.invalid_encoding');
        $this->code(fn() => sheetsCsvPreview(['csv_base64' => '***'], $this->db), 'validation.invalid_csv');
        $this->code(fn() => sheetsCsvPreview([], $this->db), 'validation.missing_csv');
    }

    public function testUnclosedQuoteReportsTheLineItOpenedOn(): void
    {
        $e = $this->code(fn() => $this->preview("a,b\n1,2\n3,\"oops\n4,5\n"), 'csv.unclosed_quote');
        $this->assertSame('Line 3 has an unclosed quote.', $e->getMessage());
        $this->assertSame(['line' => 3], $e->details);
        $e = $this->code(fn() => $this->preview("a\r\n\"two\r\nlines\"\r\n\"bad\r\n"), 'csv.unclosed_quote');
        $this->assertSame(4, $e->details['line'], 'lines inside a quoted value are counted');
    }

    public function testEmptyAndOverCapFilesAreRefusedWhole(): void
    {
        $this->code(fn() => $this->preview(''), 'csv.empty');
        $this->code(fn() => $this->preview("\n\n"), 'csv.empty');
        $this->code(fn() => $this->preview("Name,Amount\n"), 'csv.empty');

        $ok = "Name\n" . str_repeat("x\n", 10000);
        $p = $this->preview($ok);
        $this->assertSame(10000, $p['row_count']);
        $this->assertCount(20, $p['rows']);

        $e = $this->code(fn() => $this->preview($ok . "y\n"), 'csv.too_many_rows', 413);
        $this->assertSame(['row_count' => 10001, 'max_rows' => 10000], $e->details);
        $this->assertSame('This file has 10,001 rows. Sheets imports up to 10,000 rows at a time.', $e->getMessage());

        $before = $this->n('SELECT COUNT(*) FROM sheet_rows');
        $this->code(fn() => $this->import(['mode' => 'append', 'table_id' => $this->tid, 'expected_version' => $this->wb['version'],
            'csv' => $ok . "y\n"]), 'csv.too_many_rows', 413);
        $this->assertSame($before, $this->n('SELECT COUNT(*) FROM sheet_rows'), 'never a prefix');

        $this->assertSame(SHEETS_CSV_MAX_BYTES, 32 * 1024 * 1024);
        $e = $this->code(fn() => sheetsCsvRawInput(['csv' => str_repeat('a', SHEETS_CSV_MAX_BYTES + 1)]), 'csv.too_large', 413);
        $this->assertSame(SHEETS_CSV_MAX_BYTES + 1, $e->details['bytes']);
    }

    public function testTenThousandRowImportIsAccepted(): void
    {
        $csv = "Name,Amount\n";
        for ($i = 1; $i <= 10000; $i++) {
            $csv .= "Row $i,$i\n";
        }
        $out = $this->import(['mode' => 'table', 'workbook_id' => $this->wb['id'], 'expected_version' => $this->wb['version'], 'csv' => $csv, 'filename' => 'big.csv']);
        $this->assertSame(10000, $out['imported_rows']);
        $this->assertSame(10000, $this->n('SELECT COUNT(*) FROM sheet_rows WHERE table_id = ' . $out['table']['id']));
        $this->assertSame('big', $out['table']['name']);
    }

    // ------------------------------------------------------------ dates

    public function testAmbiguousDatesBlockImportUntilDateOrderIsSet(): void
    {
        $csv = "Name,When\nA,03/04/2026\nB,12/11/2026\n";
        $p = $this->preview($csv);
        $this->assertSame('date', $p['columns'][1]['type']);
        $this->assertTrue($p['ambiguous_dates']);
        $this->assertTrue($p['columns'][1]['ambiguous_dates']);
        $this->assertFalse($p['can_import']);
        $this->assertTrue($this->preview($csv, ['date_order' => 'dmy'])['can_import']);

        $before = $this->n('SELECT COUNT(*) FROM workbooks');
        $this->code(fn() => $this->import(['mode' => 'workbook', 'title' => 'Dates', 'csv' => $csv]), 'csv.date_order_required');
        $this->assertSame($before, $this->n('SELECT COUNT(*) FROM workbooks'));
        $this->code(fn() => $this->import(['mode' => 'workbook', 'title' => 'Dates', 'csv' => $csv, 'date_order' => 'ymd']), 'validation.invalid_date_order');

        $mdy = $this->import(['mode' => 'workbook', 'title' => 'US', 'csv' => $csv, 'date_order' => 'mdy']);
        $dmy = $this->import(['mode' => 'workbook', 'title' => 'EU', 'csv' => $csv, 'date_order' => 'DMY']);
        $this->assertSame(['2026-03-04', '2026-12-11'], array_column($this->rows($mdy['table']['id']), 'when'));
        $this->assertSame(['2026-04-03', '2026-11-12'], array_column($this->rows($dmy['table']['id']), 'when'));

        // Overriding the column to text removes the question.
        $asText = $this->preview($csv, ['columns' => [['index' => 1, 'type' => 'text']]]);
        $this->assertFalse($asText['ambiguous_dates']);
    }

    public function testDateColumnsThatOnlyReadOneWayNeedNoQuestion(): void
    {
        $p = $this->preview("When\n13/04/2026\n03/04/2026\n2026-01-31\n");
        $this->assertFalse($p['ambiguous_dates'], 'a 13 in the first slot forces day-first for the column');
        $out = $this->import(['mode' => 'workbook', 'title' => 'D', 'csv' => "When\n13/04/2026\n03/04/2026\n2026-01-31\n", 'date_order' => 'mdy']);
        $this->assertSame(['2026-04-13', '2026-04-03', '2026-01-31'], array_column($this->rows($out['table']['id']), 'when'));

        $this->assertSame(['order' => 'mdy', 'ambiguous' => false], sheetsCsvDatePlan(['04/13/2026', '03/04/2026']));
        $this->assertSame(['order' => null, 'ambiguous' => false], sheetsCsvDatePlan(['05/05/2026', '2026-01-01']));
        // Inconsistent column (13 first, then 13 second): each value keeps its only valid reading.
        $mixed = sheetsCsvDatePlan(['13/01/2026', '01/13/2026']);
        $this->assertSame(['order' => null, 'ambiguous' => false], $mixed);
        $this->assertSame('2026-01-13', sheetsCsvDate('13/01/2026', $mixed, null));
        $this->assertSame('2026-01-13', sheetsCsvDate('01/13/2026', $mixed, null));
        $this->assertNull(sheetsCsvDate('03/04/2026', $mixed, null), 'two readings and no order: not a date');
        $this->assertNull(sheetsCsvDate('nope', $mixed, 'mdy'));
        $this->assertSame('2026-05-05', sheetsCsvDate('05/05/2026', $mixed, null));
    }

    // ------------------------------------------------------------ import: workbook / table

    public function testWorkbookModeCreatesWorkbookTableColumnsRowsAndAnImportedRevision(): void
    {
        $csv = "Name,Amount,Stage,Done,Close,Formula,Junk\nAcme,\"1,200.50\",Lead,yes,2026-03-01,=1+1,z\nBeta,abc,Won,no,,=A1,z\n";
        $out = $this->import([
            'mode' => 'workbook', 'title' => 'Imported', 'csv' => $csv, 'filename' => 'C:\\Users\\me\\deals.csv',
            'columns' => [
                ['index' => 1, 'type' => 'number'],
                ['index' => 6, 'skip' => true],
                ['index' => 0, 'name' => 'Company'],
            ],
        ]);
        $this->assertSame('workbook', $out['mode']);
        $this->assertSame('deals.csv', $out['filename']);
        $this->assertSame($out['workbook']['id'], $out['created_workbook_id']);
        $this->assertSame($out['table']['id'], $out['created_table_id']);
        $this->assertSame('deals', $out['table']['name']);
        $this->assertSame(2, $out['imported_rows']);
        $this->assertSame(1, $out['blank_values'], '"abc" is not a number');
        $this->assertNull($out['revision_before']);
        $this->assertSame(2, $out['workbook']['version']);
        $this->assertSame(2, $out['revision']);
        $cols = $this->bySlug($out['columns']);
        $this->assertSame(['company', 'amount', 'stage', 'done', 'close', 'formula'], array_keys($cols));
        $this->assertSame('Company', $cols['company']['name']);
        $this->assertSame('single_select', $cols['stage']['col_type']);
        $this->assertSame([['label' => 'Lead', 'slot' => 1], ['label' => 'Won', 'slot' => 2]], $cols['stage']['options']);
        $this->assertSame('text', $cols['formula']['col_type']);
        $this->assertNull($cols['formula']['formula'], '"=" values never become formulas');
        $this->assertSame([
            ['company' => 'Acme', 'amount' => '1200.50', 'stage' => 'Lead', 'done' => '1', 'close' => '2026-03-01', 'formula' => '=1+1'],
            ['company' => 'Beta', 'amount' => '', 'stage' => 'Won', 'done' => '0', 'close' => '', 'formula' => '=A1'],
        ], $this->rows($out['table']['id']));

        $revs = sheetsListRevisions($out['workbook']['id'], 50, 0, $this->db);
        $this->assertSame(['Imported deals.csv', 'Created'], array_column($revs, 'change_summary'));
        $snap = sheetsGetRevision($out['workbook']['id'], 2, true, $this->db)['snapshot'];
        $this->assertCount(2, $snap['tables'][0]['rows'], 'the restorable revision after create is the imported state');
        $this->assertSame([], sheetsGetRevision($out['workbook']['id'], 1, true, $this->db)['snapshot']['tables']);
        $this->assertSame(1, $this->n("SELECT COUNT(*) FROM sheets_fts WHERE cell_text LIKE '%Acme%'"));

        $this->code(fn() => $this->import(['mode' => 'workbook', 'csv' => $csv]), 'validation.invalid_title');
        $this->code(fn() => $this->import(['mode' => 'workbook', 'title' => 'X', 'csv' => "a,b\n1,2\n",
            'columns' => [['index' => 0, 'skip' => true], ['index' => 1, 'skip' => 'yes']]]), 'csv.no_columns');
        $this->code(fn() => $this->import(['mode' => 'nope', 'csv' => $csv]), 'validation.invalid_mode');
    }

    public function testColumnOverridesAndNameDeduplication(): void
    {
        $csv = "Tag,tag,Num\nred,a,1\nblue,b,2\n,c,3.5\n";
        $p = $this->preview($csv, ['columns' => [
            ['index' => 0, 'type' => 'text'],
            ['index' => 2, 'type' => 'single_select'],
        ]]);
        $this->assertSame(['Tag', 'tag 2', 'Num'], array_column($p['columns'], 'name'));
        $this->assertSame('text', $p['columns'][0]['type']);
        $this->assertSame('single_select', $p['columns'][1]['detected_type']);
        $this->assertSame('number', $p['columns'][2]['detected_type']);
        $this->assertSame([['label' => '1', 'slot' => 1], ['label' => '2', 'slot' => 2], ['label' => '3.5', 'slot' => 3]], $p['columns'][2]['options']);

        $empty = $this->preview("a,b\n1,\n", ['columns' => [['index' => 1, 'type' => 'single_select']]]);
        $this->assertSame('text', $empty['columns'][1]['type'], 'a select with no values falls back to text');
        $num = $this->preview("a\nx\n12\n", ['columns' => [['index' => 0, 'type' => 'number']]]);
        $this->assertSame(1, $num['columns'][0]['invalid_count']);
        $this->assertSame("1 value isn't a number — it'll be left blank", $num['columns'][0]['issue']);
        $this->assertSame(1, $num['issues']['invalid_values']);

        $this->code(fn() => $this->preview($csv, ['columns' => [['index' => 9]]]), 'validation.invalid_columns');
        $this->code(fn() => $this->preview($csv, ['columns' => ['index' => 0]]), 'validation.invalid_columns');
        $this->code(fn() => $this->preview($csv, ['columns' => [['index' => 0, 'type' => 'formula']]]), 'validation.invalid_col_type');
        $this->code(fn() => $this->preview($csv, ['columns' => [['index' => 0, 'name' => str_repeat('n', 201)]]]), 'validation.invalid_name');

        $used = [];
        $long = str_repeat('é', 200);
        $this->assertSame($long, sheetsCsvUniqueName($long, $used));
        $this->assertSame(str_repeat('é', 198) . ' 2', sheetsCsvUniqueName($long, $used));
    }

    public function testTableModeCutsBeforeRevisionThenCreatesTable(): void
    {
        $v = $this->wb['version'];
        $out = $this->import(['mode' => 'table', 'workbook_id' => $this->wb['id'], 'expected_version' => $v, 'csv' => "Item,Qty\nBolt,3\n"]);
        $this->assertSame('Table 2', $out['table']['name'], 'no file name: Table {n}');
        $this->assertSame($v + 1, $out['revision_before']);
        $this->assertSame($v + 2, $out['revision']);
        $this->assertSame($v + 2, $out['workbook']['version']);
        $this->assertSame(['Imported import.csv as table "Table 2"', 'Before import of import.csv'],
            array_column(sheetsListRevisions($this->wb['id'], 2, 0, $this->db), 'change_summary'));
        $this->assertCount(1, sheetsGetRevision($this->wb['id'], $v + 1, true, $this->db)['snapshot']['tables'], 'the before revision has no new table');

        $named = $this->import(['mode' => 'table', 'workbook_id' => $this->wb['id'], 'expected_version' => $v + 2,
            'csv' => "Item\nNut\n", 'filename' => 'parts.tsv', 'table_name' => 'Parts']);
        $this->assertSame('Parts', $named['table']['name']);
        $this->assertSame('parts', $named['table']['slug']);
        $again = $this->import(['mode' => 'table', 'workbook_id' => $this->wb['id'], 'expected_version' => $v + 4,
            'csv' => "Item\nNut\n", 'filename' => 'parts.csv']);
        $this->assertSame('parts-2', $again['table']['slug']);

        // Stale expected_version: 409 with current_version, nothing written.
        $tables = $this->n('SELECT COUNT(*) FROM sheet_tables');
        $e = $this->code(fn() => $this->import(['mode' => 'table', 'workbook_id' => $this->wb['id'], 'expected_version' => $v, 'csv' => "a\n1\n"]), 'workbook.version_conflict');
        $this->assertSame($v + 6, $e->extra['current_version']);
        $this->assertSame($tables, $this->n('SELECT COUNT(*) FROM sheet_tables'));
        $this->code(fn() => $this->import(['mode' => 'table', 'workbook_id' => $this->wb['id'], 'csv' => "a\n1\n"]), 'validation.missing_expected_version');
        $this->code(fn() => $this->import(['mode' => 'table', 'workbook_id' => 999, 'expected_version' => 1, 'csv' => "a\n1\n"]), 'workbook.not_found');
        $this->code(fn() => $this->import(['mode' => 'table', 'expected_version' => 1, 'csv' => "a\n1\n"]), 'validation.missing_workbook_id');

        sheetsTrashWorkbook($this->wb['id'], $this->alice['id'], null, $this->db);
        $this->code(fn() => $this->import(['mode' => 'table', 'workbook_id' => $this->wb['id'], 'expected_version' => $v + 6, 'csv' => "a\n1\n"]), 'workbook.trashed');
        $this->code(fn() => $this->import(['mode' => 'append', 'table_id' => $this->tid, 'expected_version' => $v + 6, 'csv' => "a\n1\n"]), 'workbook.trashed');
        $this->code(fn() => $this->preview("a\n1\n", ['mode' => 'append', 'table_id' => $this->tid]), 'workbook.trashed');
    }

    public function testFailedImportIsAtomic(): void
    {
        $this->db->exec("CREATE TRIGGER boom BEFORE INSERT ON sheet_cells WHEN NEW.value_text = 'BOOM' BEGIN SELECT RAISE(ABORT, 'boom'); END");
        $snap = fn(): string => implode('/', [
            $this->n('SELECT COUNT(*) FROM workbooks'), $this->n('SELECT COUNT(*) FROM sheet_tables'),
            $this->n('SELECT COUNT(*) FROM sheet_columns'), $this->n('SELECT COUNT(*) FROM sheet_rows'),
            $this->n('SELECT COUNT(*) FROM sheet_cells'), $this->n('SELECT COUNT(*) FROM sheet_revisions'),
            $this->n('SELECT version FROM workbooks WHERE id = ' . $this->wb['id']), $this->n('SELECT COUNT(*) FROM outbox_events'),
        ]);
        $before = $snap();
        $csv = "Name,Amount\nok,1\nBOOM,2\n";
        foreach ([
            ['mode' => 'workbook', 'title' => 'Fails'],
            ['mode' => 'table', 'workbook_id' => $this->wb['id'], 'expected_version' => $this->wb['version']],
            ['mode' => 'append', 'table_id' => $this->tid, 'expected_version' => $this->wb['version']],
        ] as $in) {
            $this->throws(\PDOException::class, fn() => $this->import($in + ['csv' => $csv]));
            $this->assertSame($before, $snap(), $in['mode'] . ' left nothing behind');
        }
    }

    // ------------------------------------------------------------ import: append

    public function testAppendMapsByNameSkipsUnknownAndFormulaColumnsAndCreatesNoOptions(): void
    {
        sheetsCreateRow($this->tid, ['cells' => ['name' => 'Existing', 'amount' => '1']], $this->alice['id'], $this->db);
        $colsBefore = sheetsListColumns($this->tid, $this->db);
        $csv = "NAME,amount,Stage,Double,Unknown,done,close,Ignored\n"
            . "Acme,10,Won,999,zzz,x,2026-05-01,q\n"
            . "Beta,abc,Lost,1,zzz,maybe,05/06/2026,q\n";
        $v = $this->wb['version'];
        $p = $this->preview($csv, ['mode' => 'append', 'table_id' => $this->tid, 'workbook_id' => $this->wb['id'],
            'columns' => [['index' => 7, 'skip' => true], ['index' => 1, 'type' => 'text', 'name' => 'Nope']]]);
        $status = array_column($p['columns'], 'status', 'header');
        $this->assertSame(['NAME' => 'matched', 'amount' => 'matched', 'Stage' => 'matched', 'Double' => 'formula',
            'Unknown' => 'unmatched', 'done' => 'matched', 'close' => 'matched', 'Ignored' => 'skipped'], $status);
        $this->assertSame('number', $p['columns'][1]['type'], 'matched columns keep their type');
        $this->assertSame('Amount', $p['columns'][1]['name']);
        $this->assertSame($this->cols['amount']['id'], $p['columns'][1]['column_id']);
        $this->assertSame('computed — skipped', $p['columns'][3]['issue']);
        $this->assertSame('skipped — no column "Unknown"', $p['columns'][4]['issue']);
        $this->assertNull($p['columns'][4]['column_id']);
        $this->assertSame(['Unknown'], $p['issues']['skipped_headers']);
        $this->assertSame(['Double'], $p['issues']['formula_headers']);
        $this->assertTrue($p['ambiguous_dates'], '05/06/2026 in a date column');
        $this->assertSame($this->tid, $p['table_id']);
        $this->assertSame($this->wb['id'], $p['workbook_id']);

        $out = $this->import(['mode' => 'append', 'table_id' => $this->tid, 'expected_version' => $v, 'csv' => $csv,
            'filename' => 'more.csv', 'date_order' => 'dmy']);
        $this->assertSame('append', $out['mode']);
        $this->assertSame(2, $out['imported_rows']);
        $this->assertSame(3, $out['blank_values'], 'abc, Lost (not an option), maybe');
        $this->assertSame(['Unknown', 'Ignored'], $out['skipped_headers']);
        $this->assertSame(['Double'], $out['formula_headers']);
        $this->assertNull($out['created_table_id']);
        $this->assertNull($out['created_workbook_id']);
        $this->assertSame($v + 1, $out['revision_before']);
        $this->assertNull($out['revision']);
        $this->assertSame($v + 1, $out['workbook']['version'], 'appending rows bumps only for the before revision');
        $this->assertSame($colsBefore, sheetsListColumns($this->tid, $this->db), 'append never creates columns or options');
        $rows = $this->rows($this->tid);
        $this->assertCount(3, $rows);
        $this->assertSame(['name' => 'Acme', 'amount' => '10', 'stage' => 'Won', 'done' => '1', 'close' => '2026-05-01', 'double' => '20'], $rows[1]);
        $this->assertSame(['name' => 'Beta', 'amount' => '', 'stage' => '', 'done' => '', 'close' => '2026-06-05', 'double' => '0'], $rows[2]);
        $this->assertSame(1, $this->n("SELECT COUNT(*) FROM sheets_fts WHERE cell_text LIKE '%Beta%'"));

        // The pre-import revision restores the table as it was.
        $rev = sheetsListRevisions($this->wb['id'], 1, 0, $this->db)[0];
        $this->assertSame('Before import of more.csv', $rev['change_summary']);
        $this->assertSame($v + 1, $rev['version']);
        sheetsRestoreRevision($this->wb['id'], $v + 1, ['expected_version' => $v + 1], $this->alice['id'], $this->db);
        $this->assertSame([['name' => 'Existing', 'amount' => '1', 'stage' => '', 'done' => '', 'close' => '', 'double' => '2']], $this->rows($this->tid));
    }

    public function testAppendTargetErrors(): void
    {
        $v = $this->wb['version'];
        $this->code(fn() => $this->import(['mode' => 'append', 'table_id' => $this->tid, 'expected_version' => $v, 'csv' => "Zip\n1\n"]), 'csv.no_columns');
        $this->code(fn() => $this->import(['mode' => 'append', 'table_id' => 999, 'expected_version' => $v, 'csv' => "Name\n1\n"]), 'table.not_found');
        $other = sheetsCreateWorkbook(['title' => 'Other'], $this->alice['id'], $this->db);
        $this->code(fn() => $this->import(['mode' => 'append', 'table_id' => $this->tid, 'workbook_id' => $other['id'], 'expected_version' => $v, 'csv' => "Name\n1\n"]), 'table.not_found');
        $this->code(fn() => $this->import(['mode' => 'append', 'expected_version' => $v, 'csv' => "Name\n1\n"]), 'validation.missing_table_id');
        // Duplicate header names: only the first writes the column.
        $out = $this->import(['mode' => 'append', 'table_id' => $this->tid, 'workbook_id' => (string)$this->wb['id'], 'expected_version' => $v, 'csv' => "Name,name\nA,B\n"]);
        $this->assertSame(['name'], $out['skipped_headers']);
        $this->assertSame('A', $this->rows($this->tid)[0]['name']);
    }

    public function testAgentsNeedFullManageToImport(): void
    {
        $bot = sheetsCreateUser(['username' => 'bot', 'email' => 'bot@example.com', 'account_type' => 'agent'], $this->db);
        $in = ['mode' => 'append', 'table_id' => $this->tid, 'expected_version' => $this->wb['version'], 'csv' => "Name\nA\n"];
        $this->code(fn() => sheetsImportCsv($in, $bot, $this->db), 'policy.write_denied');
        $this->code(fn() => sheetsImportCsv(['mode' => 'workbook', 'title' => 'T', 'csv' => "a\n1\n"], $bot, $this->db), 'policy.write_denied');
        sheetsSetAgentPolicy($bot['id'], $this->wb['id'], 'read_only', $this->db);
        $this->code(fn() => sheetsImportCsv($in, $bot, $this->db), 'policy.write_denied');
        sheetsSetAgentPolicy($bot['id'], $this->wb['id'], 'full_manage', $this->db);
        $this->assertSame(1, sheetsImportCsv($in, $bot, $this->db)['imported_rows']);
        $this->assertSame(1, sheetsCsvPreview(['csv' => "a\n1\n"], $this->db)['row_count'], 'preview needs no write policy');
    }

    // ------------------------------------------------------------ export

    private function exportFixture(): array
    {
        $v = $this->wb['version'];
        $c = sheetsCreateColumn($this->tid, ['name' => '=Evil', 'col_type' => 'text', 'expected_version' => $v], $this->alice['id'], $this->db);
        $c2 = sheetsCreateColumn($this->tid, ['name' => 'Ratio', 'col_type' => 'number', 'formula' => '= 10 / [Amount]', 'expected_version' => $v + 1], $this->alice['id'], $this->db);
        $this->wb = $c2['workbook'];
        $rows = [
            ['name' => '=1+1', 'amount' => '-5', 'stage' => 'Won', 'done' => '1', 'close' => '2026-01-02', 'evil' => '+x'],
            ['name' => 'Plain, "quoted"', 'amount' => '0', 'stage' => '', 'done' => '0', 'close' => '', 'evil' => "@cmd\nnext"],
            ['name' => "\tTab", 'amount' => '12000.50', 'stage' => 'Lead', 'done' => '', 'close' => '', 'evil' => '-y'],
            ['name' => "\rCR", 'amount' => '+7', 'stage' => '', 'done' => '', 'close' => '', 'evil' => 'safe'],
        ];
        foreach ($rows as $r) {
            sheetsCreateRow($this->tid, ['cells' => $r], $this->alice['id'], $this->db);
        }
        return ['evil' => $c['column'], 'ratio' => $c2['column']];
    }

    public function testExportFormatBomCrlfQuotingAndInjectionGuard(): void
    {
        $this->exportFixture();
        $out = sheetsExportCsv($this->tid, [], $this->db);
        $this->assertSame('pipeline-deals.csv', $out['filename']);
        $this->assertSame('all', $out['view']);
        $this->assertSame(4, $out['row_count']);
        $this->assertSame(8, $out['column_count']);
        $this->assertStringStartsWith("\xEF\xBB\xBF", $out['body']);
        $expected = "\xEF\xBB\xBF"
            . "Name,Amount,Stage,Done,Close,Double,'=Evil,Ratio\r\n"
            . "'=1+1,-5,Won,TRUE,2026-01-02,-10,'+x,-2\r\n"
            . "\"Plain, \"\"quoted\"\"\",0,,FALSE,,0,\"'@cmd\nnext\",\r\n"
            . "'\tTab,12000.50,Lead,FALSE,,24001,'-y,0.00083329861256\r\n"
            . "\"'\rCR\",7,,FALSE,,14,safe,1.42857142857143\r\n";
        $this->assertSame($expected, $out['body']);
        $this->assertSame(4, substr_count($out['body'], "\r\n") - 1, 'every record ends CRLF');

        $this->assertSame("'=x", sheetsCsvGuard('=x'));
        $this->assertSame('', sheetsCsvGuard(''));
        $this->assertSame('"a""b"', sheetsCsvField('a"b'));
        $this->assertSame('ab', sheetsCsvField('ab'));
        $this->assertSame("'-", sheetsCsvExportValue(['col_type' => 'number'], '-'), 'a non-number in a number column is guarded');
        $this->assertSame("'=2026", sheetsCsvExportValue(['col_type' => 'date'], '=2026'));
    }

    public function testFormulaErrorsExportEmpty(): void
    {
        $this->exportFixture();
        $body = sheetsExportCsv($this->tid, [], $this->db)['body'];
        $line = explode("\r\n", $body)[2];
        $this->assertStringEndsWith(',', $line, 'division by zero stores an error, exported as empty');
    }

    public function testExportShownHonoursFilterSortAndHide(): void
    {
        $this->exportFixture();
        $out = sheetsExportCsv($this->tid, ['view' => 'shown', 'sort' => '-amount', 'f' => ['done:unchecked'], 'hide' => 'close, evil,ratio,stage'], $this->db);
        $this->assertSame('shown', $out['view']);
        $this->assertSame(3, $out['row_count']);
        $this->assertSame("\xEF\xBB\xBFName,Amount,Done,Double\r\n'\tTab,12000.50,FALSE,24001\r\n\"'\rCR\",7,FALSE,14\r\n\"Plain, \"\"quoted\"\"\",0,FALSE,0\r\n", $out['body']);
        $this->assertSame(4, sheetsExportCsv($this->tid, ['view' => 'all', 'f' => ['done:checked'], 'hide' => 'name'], $this->db)['row_count'], 'view=all ignores personal state');
        $this->assertSame(['a', 'b'], sheetsCsvHideList(['A', ' b ', 'a', 7]));
        $this->assertSame([], sheetsCsvHideList(null));

        $this->code(fn() => sheetsExportCsv($this->tid, ['view' => 'shown', 'hide' => 'name'], $this->db), 'validation.invalid_hide');
        $this->code(fn() => sheetsExportCsv($this->tid, ['view' => 'shown', 'hide' => 'ghost'], $this->db), 'validation.invalid_hide');
        $this->code(fn() => sheetsExportCsv($this->tid, ['view' => 'shown', 'f' => ['ghost:empty']], $this->db), 'validation.invalid_filter');
        $this->code(fn() => sheetsExportCsv($this->tid, ['view' => 'pivot'], $this->db), 'validation.invalid_view');
        $this->code(fn() => sheetsExportCsv(999, [], $this->db), 'table.not_found');
        sheetsTrashWorkbook($this->wb['id'], $this->alice['id'], null, $this->db);
        $this->code(fn() => sheetsExportCsv($this->tid, [], $this->db), 'workbook.trashed');
    }

    public function testImportedFileRoundTripsThroughExport(): void
    {
        $csv = "\xEF\xBB\xBFName,Amount,Done\r\n\"Acme, Inc\",-3.25,TRUE\r\n=cmd,10,FALSE\r\n";
        $out = $this->import(['mode' => 'workbook', 'title' => 'Round', 'csv' => $csv, 'filename' => 'round.csv']);
        $body = sheetsExportCsv($out['table']['id'], [], $this->db)['body'];
        $this->assertSame("\xEF\xBB\xBFName,Amount,Done\r\n\"Acme, Inc\",-3.25,TRUE\r\n'=cmd,10,FALSE\r\n", $body);
    }

    // ------------------------------------------------------------ request plumbing

    public function testRequestInputJsonMultipartAndRawResponse(): void
    {
        $GLOBALS['__sheets_raw_body'] = json_encode(['csv' => "a\n1\n", 'columns' => json_encode([['index' => 0, 'skip' => true]])]);
        $in = sheetsCsvRequestInput();
        $this->assertSame([['index' => 0, 'skip' => true]], $in['columns']);

        $GLOBALS['__sheets_raw_body'] = '';
        $_POST = ['mode' => 'workbook'];
        $_FILES = ['file' => ['name' => 'x.csv', 'tmp_name' => '/etc/hostname', 'error' => UPLOAD_ERR_OK]];
        $this->code(fn() => sheetsCsvRequestInput(), 'csv.upload_failed');
        $_FILES = ['file' => ['name' => 'x.csv', 'tmp_name' => '', 'error' => UPLOAD_ERR_PARTIAL]];
        $this->code(fn() => sheetsCsvRequestInput(), 'csv.upload_failed');

        $this->assertSame('import.csv', sheetsCsvFilename(null));
        $this->assertSame('a.csv', sheetsCsvFilename("../dir/a\x01.csv"));
        $this->assertSame(',', sheetsCsvDelimiterName(','));

        try {
            sheetsRawResponse("x\r\n", ['Content-Type' => 'text/csv; charset=utf-8']);
            $this->fail('expected SheetsApiResponse');
        } catch (\SheetsApiResponse $r) {
            $this->assertSame(200, $r->status);
            $this->assertSame("x\r\n", $r->body);
            $this->assertSame(['Content-Type' => 'text/csv; charset=utf-8'], $r->extraHeaders);
        }
    }

    public function testPreviewModesUseTheirTargets(): void
    {
        $p = $this->preview("Name\nA\n", ['mode' => 'table', 'workbook_id' => $this->wb['id']]);
        $this->assertSame($this->wb['id'], $p['workbook_id']);
        $this->assertNull($p['table_id']);
        $this->code(fn() => $this->preview("Name\nA\n", ['mode' => 'table', 'workbook_id' => 404]), 'workbook.not_found');
        $none = $this->preview("Zip\n1\n", ['mode' => 'append', 'table_id' => $this->tid]);
        $this->assertFalse($none['can_import'], 'nothing matches');
    }
}
