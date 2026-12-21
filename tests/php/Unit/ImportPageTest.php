<?php
declare(strict_types=1);

namespace SanctumSheets\Tests\Unit;

use PDO;
use SanctumSheets\Tests\TestCase;
use SheetsPageRedirect;

/** P5-2: the CSV import mapping screen (VISUAL-SPEC §7.1–7.3) — GET rendering per mode and the same-page PRG import. */
final class ImportPageTest extends TestCase
{
    private const CONTEXT_KEYS = ['page', 'workbook_id', 'workbook_version', 'table_id', 'row_id', 'column_id', 'filter_active', 'focused_proposal_id'];

    private PDO $db;
    private string $publicDir;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../../public/includes/layout.php';
        require_once __DIR__ . '/../../../public/includes/workbooks.php';
        require_once __DIR__ . '/../../../public/includes/csv.php';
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

    private function user(string $name = 'alice'): array
    {
        return sheetsCreateUser(['username' => $name, 'email' => "$name@example.com", 'password' => 'password-123', 'display_name' => ucfirst($name)], $this->db);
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

    private function scalar(string $sql, array $params = []): int
    {
        $st = $this->db->prepare($sql);
        $st->execute($params);
        return (int)$st->fetchColumn();
    }

    private function importPost(array $fields): array
    {
        return $this->post('admin/import.php', $fields + ['action' => 'import', 'first_row_is_column_names' => '1']);
    }

    // ------------------------------------------------------------ GET

    public function testRendersEachModeWithContextAndGridMode(): void
    {
        $u = $this->user();
        $this->signIn($u);
        $made = sheetsCreateWorkbookForUi($u['id'], 'Pipeline', $this->db);
        $wbId = $made['workbook']['id'];
        $table = $made['table'];

        $cases = [
            [['mode' => 'workbook'], 'workbook', null, null],
            [[], 'workbook', null, null],
            [['mode' => 'replace'], 'workbook', null, null],
            [['mode' => 'table', 'wb' => $wbId], 'table', $wbId, null],
            [['mode' => 'append', 'wb' => $wbId, 't' => $table['slug']], 'append', $wbId, $table['id']],
        ];
        foreach ($cases as [$get, $mode, $ctxWb, $ctxTable]) {
            [$html, $r] = $this->page('admin/import.php', 'GET', $get);
            $label = json_encode($get);
            $this->assertNull($r, $label);
            $this->assertStringContainsString('data-sheet-mode="grid" data-sheet-page="import"', $html, $label);
            $this->assertMatchesRegularExpression('#<form id="sheet-import" class="sheet-import__form" data-mode="' . $mode . '" method="post" action="/admin/import.php"#', $html, $label);
            $this->assertSame(1, substr_count($html, 'id="sheet-import"'), $label);
            $ctx = $this->contextFrom($html);
            $this->assertSame(self::CONTEXT_KEYS, array_keys($ctx), $label);
            $this->assertSame(['page' => 'import', 'workbook_id' => $ctxWb, 'workbook_version' => null, 'table_id' => $ctxTable, 'row_id' => null,
                'column_id' => null, 'filter_active' => false, 'focused_proposal_id' => null], $ctx, $label);
            $this->assertStringContainsString('<input type="hidden" name="mode" value="' . $mode . '">', $html, $label);
            $this->assertStringContainsString('<script src="/assets/js/import.js?v=', $html, $label);
            $this->assertStringNotContainsString('<script>', $html, 'no inline script');
            $this->assertStringNotContainsString('style="', $html, 'no inline style');
        }

        // Per-mode fields: workbook title, table name, append's hidden table id. Never the workbook title in the context.
        [$html] = $this->page('admin/import.php', 'GET', ['mode' => 'workbook']);
        $this->assertStringContainsString('name="title"', $html);
        $this->assertStringNotContainsString('name="table_name"', $html);
        $this->assertStringNotContainsString('name="workbook_id"', $html);
        [$html] = $this->page('admin/import.php', 'GET', ['mode' => 'table', 'wb' => $wbId]);
        $this->assertStringContainsString('name="table_name"', $html);
        $this->assertStringContainsString('<input type="hidden" name="workbook_id" value="' . $wbId . '">', $html);
        $this->assertStringNotContainsString('Pipeline', (string)json_encode($this->contextFrom($html)), 'no content in the context');
        [$html] = $this->page('admin/import.php', 'GET', ['mode' => 'append', 'wb' => $wbId, 't' => $table['slug']]);
        $this->assertStringContainsString('<input type="hidden" name="table_id" value="' . $table['id'] . '">', $html);
        $this->assertStringNotContainsString('name="title"', $html);
        $this->assertStringNotContainsString('name="table_name"', $html);
        $this->assertStringContainsString('<a data-bb="back" href="/admin/workbook.php?id=' . $wbId . '&amp;t=' . $table['slug'] . '">', $html);
    }

    public function testTemplateHasPrimaryDateQuestionAndColumnControls(): void
    {
        $this->signIn($this->user());
        [$html] = $this->page('admin/import.php', 'GET', ['mode' => 'workbook']);
        $this->assertStringContainsString('<button type="submit" class="btn btn-primary" id="sheet-import-submit" disabled>Import <span data-import-count>0</span> rows</button>', $html);
        $this->assertStringContainsString('accept=".csv,.tsv,.txt,text/csv,text/tab-separated-values"', $html);
        $this->assertStringNotContainsString('xlsx', strtolower($html));
        $this->assertStringNotContainsString('Replace this table', $html);
        // Delimiter (, ; Tab) and encoding selects; the Windows-1252 note.
        $this->assertStringContainsString('name="delimiter"', $html);
        foreach (['<option value=",">,</option>', '<option value=";">;</option>', '<option value="tab">Tab</option>',
            '<option value="utf-8">UTF-8</option>', '<option value="utf-8-bom">UTF-8 with BOM</option>', '<option value="windows-1252">Windows-1252</option>'] as $opt) {
            $this->assertStringContainsString($opt, $html);
        }
        $this->assertStringContainsString('Read as Windows-1252', $html);
        // First row is column names: on by default (with a 0 fallback so unchecking posts "0").
        $this->assertStringContainsString('<input type="hidden" name="first_row_is_column_names" value="0">', $html);
        $this->assertMatchesRegularExpression('#name="first_row_is_column_names" value="1" checked>#', $html);
        $this->assertStringContainsString('First row is column names', $html);
        // ONE date question for the whole file, no default.
        $this->assertStringContainsString('<legend class="sheet-import-dates__legend">Dates are:</legend>', $html);
        $this->assertSame(2, substr_count($html, 'name="date_order"'));
        $this->assertStringContainsString('value="mdy" autocomplete="off">', $html);
        $this->assertStringContainsString('>Month first</label>', $html);
        $this->assertStringContainsString('>Day first</label>', $html);
        $this->assertStringNotContainsString('name="date_order" id="sheet-import-mdy" value="mdy" checked', $html);
        // Column mapper template: name, type select (labels -> values), Skip, issue line.
        $this->assertStringContainsString('<template id="sheet-import-col-tpl">', $html);
        $this->assertStringContainsString('<div class="sheet-import-col" data-index="">', $html);
        foreach (['text' => 'Text', 'number' => 'Number', 'date' => 'Date', 'checkbox' => 'Checkbox', 'single_select' => 'Select'] as $v => $l) {
            $this->assertStringContainsString('<option value="' . $v . '">' . $l . '</option>', $html);
        }
        $this->assertStringContainsString('data-col-label="skip">Skip</label>', $html);
        $this->assertStringContainsString('data-col="issue"', $html);
        $this->assertStringContainsString('class="sheet-import-preview"', $html);
    }

    public function testUnknownTargetsAre404AndTrashedTargetHasNoForm(): void
    {
        $u = $this->user();
        $this->signIn($u);
        $made = sheetsCreateWorkbookForUi($u['id'], 'Pipeline', $this->db);
        $wbId = $made['workbook']['id'];
        $other = sheetsCreateWorkbookForUi($u['id'], 'Other', $this->db);

        foreach ([
            ['mode' => 'append', 'wb' => $wbId, 't' => 'nope'],
            ['mode' => 'append', 'wb' => $wbId],
            ['mode' => 'append', 'wb' => $wbId, 't' => $other['table']['slug'] . '-x'],
            ['mode' => 'table'],
            ['mode' => 'table', 'wb' => 999],
            ['mode' => 'append', 'wb' => 'x', 't' => $made['table']['slug']],
        ] as $get) {
            [$html, $r] = $this->page('admin/import.php', 'GET', $get);
            $this->assertNull($r);
            $this->assertSame(404, $GLOBALS['__sheets_page_status'] ?? null, json_encode($get));
            $this->assertStringNotContainsString('id="sheet-import"', $html);
        }

        sheetsTrashWorkbook($wbId, $u['id'], null, $this->db);
        foreach ([['mode' => 'table', 'wb' => $wbId], ['mode' => 'append', 'wb' => $wbId, 't' => $made['table']['slug']]] as $get) {
            [$html] = $this->page('admin/import.php', 'GET', $get);
            $this->assertNull($GLOBALS['__sheets_page_status'] ?? null);
            $this->assertStringNotContainsString('<form id="sheet-import"', $html);
            $this->assertStringContainsString('<div class="alert alert-danger sheet-alert" role="alert" data-import-trashed>“Pipeline” is in Trash.', $html);
            $this->assertSame('import', $this->contextFrom($html)['page']);
        }
    }

    public function testAgentsAndSignedOutSessionsCannotUseThePage(): void
    {
        [, $r] = $this->page('admin/import.php', 'GET', ['mode' => 'workbook']);
        $this->assertStringStartsWith('/admin/login.php?next=', $r->location);

        $this->signIn($this->agent());
        [, $r] = $this->page('admin/import.php', 'GET', ['mode' => 'workbook']);
        $this->assertStringStartsWith('/admin/login.php?next=', $r->location);
        [, $r] = $this->importPost(['mode' => 'workbook', 'csv_base64' => base64_encode("Name\nA\n"), 'filename' => 'a.csv']);
        $this->assertStringStartsWith('/admin/login.php?next=', $r->location);
        $this->assertSame(0, $this->scalar('SELECT COUNT(*) FROM workbooks'));
    }

    // ------------------------------------------------------------ POST action=import

    public function testWorkbookModeImportsAndRedirectsWithToastAndTrashUndo(): void
    {
        $u = $this->user();
        $this->signIn($u);
        $csv = "Name,Amount,Stage\nAcme,1200,Lead\nGlobex,lots,Won\n=SUM(A1),3,Lead\n";
        [, $r] = $this->importPost([
            'mode' => 'workbook', 'csv_base64' => base64_encode($csv), 'filename' => 'deals.csv', 'title' => '',
            'delimiter' => ',', 'encoding' => 'utf-8', 'columns' => json_encode([['index' => 1, 'type' => 'number']]),
        ]);
        $this->assertNotNull($r);
        $this->assertSame(303, $r->status);
        $wb = sheetsListWorkbooks([], $this->db)[0];
        $this->assertSame('deals', $wb['title'], 'title defaults to the file name without its extension');
        $tables = sheetsListTables($wb['id'], $this->db);
        $this->assertCount(1, $tables);
        $this->assertSame('/admin/workbook.php?id=' . $wb['id'] . '&t=' . $tables[0]['slug'], $r->location);
        $this->assertSame(3, $tables[0]['row_count']);
        $this->assertSame(['Imported 3 rows · 1 value left blank'], $this->flashes());
        $flash = $_SESSION['sheets_flash'][0];
        $this->assertSame('success', $flash['type']);
        $this->assertSame(['action' => '/admin/workbook.php', 'fields' => ['action' => 'trash', 'id' => $wb['id']]], $flash['undo']);
        // "=" cells are stored verbatim as text.
        $this->assertSame(1, $this->scalar("SELECT COUNT(*) FROM sheet_cells WHERE value_text = '=SUM(A1)'"));
        $this->assertSame(1, $this->scalar("SELECT COUNT(*) FROM audit_logs WHERE action = 'workbook.import_csv'"));

        // No blanks -> the " · {m} values left blank" part is omitted; an explicit title wins.
        unset($_SESSION['sheets_flash']);
        [, $r] = $this->importPost(['mode' => 'workbook', 'csv_base64' => base64_encode("Name\nA\n"), 'filename' => 'x.csv', 'title' => 'Leads 2026']);
        $this->assertSame(['Imported 1 row'], $this->flashes());
        $this->assertSame('Leads 2026', sheetsListWorkbooks([], $this->db)[0]['title']);
        $this->assertStringStartsWith('/admin/workbook.php?id=', $r->location);
    }

    public function testTableAndAppendModesUseCurrentVersionAndRestoreUndo(): void
    {
        $u = $this->user();
        $this->signIn($u);
        $made = sheetsCreateWorkbookForUi($u['id'], 'Pipeline', $this->db);
        $wbId = $made['workbook']['id'];

        [, $r] = $this->importPost(['mode' => 'table', 'workbook_id' => (string)$wbId, 'csv_base64' => base64_encode("City,Pop\nOslo,700000\n"),
            'filename' => 'cities.csv', 'table_name' => '']);
        $tables = sheetsListTables($wbId, $this->db);
        $this->assertCount(2, $tables);
        $this->assertSame('cities', $tables[1]['name']);
        $this->assertSame('/admin/workbook.php?id=' . $wbId . '&t=' . $tables[1]['slug'], $r->location);
        $flash = $_SESSION['sheets_flash'][0];
        $this->assertSame('Imported 1 row', $flash['message']);
        $this->assertSame('/admin/history.php', $flash['undo']['action']);
        $this->assertSame(['action' => 'restore', 'wb' => $wbId, 'return' => 'workbook'], array_diff_key($flash['undo']['fields'], ['version' => 1]));
        $this->assertGreaterThan(0, $flash['undo']['fields']['version']);

        // Append: headers -> existing columns by name; unmatched headers skipped.
        unset($_SESSION['sheets_flash']);
        $table = $made['table'];
        $before = sheetsRequireWorkbook($wbId, false, $this->db)['version'];
        [, $r] = $this->importPost(['mode' => 'append', 'workbook_id' => (string)$wbId, 'table_id' => (string)$table['id'],
            'csv_base64' => base64_encode("name,Extra\nAcme,1\nGlobex,2\n"), 'filename' => 'more.csv']);
        $this->assertSame('/admin/workbook.php?id=' . $wbId . '&t=' . $table['slug'], $r->location);
        $this->assertSame(['Imported 2 rows'], $this->flashes());
        $undo = $_SESSION['sheets_flash'][0]['undo'];
        $this->assertSame(['action' => 'restore', 'wb' => $wbId, 'version' => $before + 1, 'return' => 'workbook'], $undo['fields']);
        $this->assertSame(3, $this->scalar('SELECT COUNT(*) FROM sheet_rows WHERE table_id = ?', [$table['id']]));
    }

    public function testAppendOver10000RowsIsRefusedWholeAndNothingIsWritten(): void
    {
        $u = $this->user();
        $this->signIn($u);
        $made = sheetsCreateWorkbookForUi($u['id'], 'Pipeline', $this->db);
        $wbId = $made['workbook']['id'];
        $table = $made['table'];
        $version = sheetsRequireWorkbook($wbId, false, $this->db)['version'];
        $rows = $this->scalar('SELECT COUNT(*) FROM sheet_rows');
        $revisions = $this->scalar('SELECT COUNT(*) FROM sheet_revisions');

        $csv = "Name\n" . str_repeat("Acme\n", 10001);
        [, $r] = $this->importPost(['mode' => 'append', 'workbook_id' => (string)$wbId, 'table_id' => (string)$table['id'],
            'csv_base64' => base64_encode($csv), 'filename' => 'big.csv']);
        $this->assertSame(303, $r->status);
        $this->assertSame('/admin/import.php?mode=append&wb=' . $wbId . '&t=' . $table['slug'], $r->location);
        $this->assertSame('danger', $_SESSION['sheets_flash'][0]['type']);
        $this->assertSame(['This file has 10,001 rows. Sheets imports up to 10,000 rows at a time.'], $this->flashes());
        $this->assertSame($rows, $this->scalar('SELECT COUNT(*) FROM sheet_rows'));
        $this->assertSame($revisions, $this->scalar('SELECT COUNT(*) FROM sheet_revisions'));
        $this->assertSame($version, sheetsRequireWorkbook($wbId, false, $this->db)['version']);

        // The flash renders as an inline danger alert on the import screen it returns to.
        [$html] = $this->page('admin/import.php', 'GET', ['mode' => 'append', 'wb' => $wbId, 't' => $table['slug']]);
        $this->assertStringContainsString('Sheets imports up to 10,000 rows at a time.', $html);
    }

    public function testDomainErrorsFlashAndRedirectBack(): void
    {
        $this->signIn($this->user());
        // Ambiguous dates without an answer.
        [, $r] = $this->importPost(['mode' => 'workbook', 'csv_base64' => base64_encode("When\n03/04/2026\n05/06/2026\n"), 'filename' => 'd.csv']);
        $this->assertSame('/admin/import.php?mode=workbook', $r->location);
        $this->assertStringContainsString('Dates in this file read both ways', $this->flashes()[0]);
        $this->assertSame(0, $this->scalar('SELECT COUNT(*) FROM workbooks'));
        // Answered -> imported.
        unset($_SESSION['sheets_flash']);
        [, $r] = $this->importPost(['mode' => 'workbook', 'csv_base64' => base64_encode("When\n03/04/2026\n05/06/2026\n"), 'filename' => 'd.csv', 'date_order' => 'dmy']);
        $this->assertStringStartsWith('/admin/workbook.php?id=', $r->location);
        $this->assertSame(1, $this->scalar("SELECT COUNT(*) FROM sheet_cells WHERE value_text = '2026-04-03'"));

        // Empty file, unclosed quote, missing file.
        foreach ([["Name\n", 'This file has no rows.'], ["Name\n\"Acme\n", 'Line 2 has an unclosed quote.']] as [$csv, $msg]) {
            unset($_SESSION['sheets_flash']);
            $this->importPost(['mode' => 'workbook', 'csv_base64' => base64_encode($csv), 'filename' => 'e.csv']);
            $this->assertSame([$msg], $this->flashes());
        }
        unset($_SESSION['sheets_flash']);
        [, $r] = $this->importPost(['mode' => 'workbook', 'filename' => 'e.csv']);
        $this->assertSame('/admin/import.php?mode=workbook', $r->location);
        $this->assertCount(1, $this->flashes());
    }

    public function testBadCsrfIsRefused(): void
    {
        $u = $this->user();
        $this->signIn($u);
        $made = sheetsCreateWorkbookForUi($u['id'], 'Pipeline', $this->db);
        [, $r] = $this->page('admin/import.php', 'POST', [], ['action' => 'import', 'mode' => 'table', 'workbook_id' => (string)$made['workbook']['id'],
            'csv_base64' => base64_encode("Name\nA\n"), 'filename' => 'a.csv', 'csrf_token' => 'nope']);
        $this->assertSame(303, $r->status);
        $this->assertSame('/admin/import.php?mode=table&wb=' . $made['workbook']['id'], $r->location);
        $this->assertSame(['Your session expired. Please try again.'], $this->flashes());
        $this->assertCount(1, sheetsListTables($made['workbook']['id'], $this->db));
    }
}
