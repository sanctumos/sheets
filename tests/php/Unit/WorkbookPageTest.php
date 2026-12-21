<?php
declare(strict_types=1);

namespace SanctumSheets\Tests\Unit;

use PDO;
use SanctumSheets\Tests\TestCase;
use SheetsApiResponse;
use SheetsConflictException;
use SheetsNotFoundException;
use SheetsPageRedirect;
use SheetsValidationException;

/**
 * P5-2: the workbook grid page (§5), its server helpers (grid.php: windows, locate, batch paste / clear, multi-row
 * delete, duplicate), the B5 "Before …" cuts, the session-end cut, export.php, and the History restore label.
 */
final class WorkbookPageTest extends TestCase
{
    private PDO $db;
    private string $publicDir;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../../public/includes/layout.php';
        require_once __DIR__ . '/../../../public/includes/workbooks.php';
        require_once __DIR__ . '/../../../public/includes/grid.php';
        require_once __DIR__ . '/../../../public/includes/history.php';
        require_once __DIR__ . '/../../../public/includes/proposals.php';
        $GLOBALS['__sheets_test_mode'] = true;
        $_SESSION = [];
        $_SERVER = ['REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '127.0.0.1'];
        $_GET = $_POST = [];
        unset($GLOBALS['__sheets_layout'], $GLOBALS['__sheets_page_status']);
        $this->db = $this->memDb();
        $GLOBALS['__sheets_db'] = $this->db;
        $this->publicDir = (string)realpath(__DIR__ . '/../../../public');
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__sheets_test_mode'], $GLOBALS['__sheets_layout'], $GLOBALS['__sheets_page_status']);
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

    /** @return array{0:string,1:?SheetsPageRedirect} */
    private function page(string $file, string $method = 'GET', array $get = [], array $post = []): array
    {
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['QUERY_STRING'] = http_build_query($get);
        $_SERVER['REQUEST_URI'] = '/' . $file . ($get ? '?' . $_SERVER['QUERY_STRING'] : '');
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

    /** A page GET with a raw query string (repeated f=…). */
    private function pageQs(string $file, string $qs): string
    {
        parse_str($qs, $get);
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['QUERY_STRING'] = $qs;
        $_SERVER['REQUEST_URI'] = '/' . $file . '?' . $qs;
        $_GET = $get;
        $_POST = [];
        unset($GLOBALS['__sheets_layout'], $GLOBALS['__sheets_page_status']);
        ob_start();
        try {
            include $this->publicDir . '/' . $file;
        } finally {
            $out = (string)ob_get_clean();
        }
        return $out;
    }

    private function post(string $file, array $post): array
    {
        return $this->page($file, 'POST', [], $post + ['csrf_token' => sheetsCsrfToken()]);
    }

    private function signIn(array $user): void
    {
        $_SESSION['sheets_user_id'] = $user['id'];
        unset($_SESSION['sheets_flash']);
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

    private function dataIsland(string $html): array
    {
        $this->assertSame(1, preg_match('#<script type="application/json" id="sheet-grid-data">(.*?)</script>#s', $html, $m));
        $d = json_decode($m[1], true);
        $this->assertIsArray($d);
        return $d;
    }

    private function revisionSummaries(int $wbId): array
    {
        return array_column(sheetsListRevisions($wbId, 100, 0, $this->db), 'change_summary', 'version');
    }

    /**
     * "Deals": Name (text) · Stage (select Won/Lost) · Amount (number) · Div (number) · Close (date) · Done (checkbox)
     * · Ratio = [Amount] / [Div] (formula). Rows: Acme (Won, 12000.5, Div 2), Birch (Lost, 3400, Div 0 → ⚠ error),
     * Cobalt (Won, 4200, Div 1). A snapshot is cut after seeding, so row writes since the latest revision are none.
     *
     * @return array{wb:int, table:int, cols:array<string,int>, rows:array<string,int>}
     */
    private function seed(array $u): array
    {
        $made = sheetsCreateWorkbookForUi($u['id'], 'Q4 pipeline', $this->db);
        $wbId = $made['workbook']['id'];
        $tid = $made['table']['id'];
        sheetsUpdateTable($tid, ['name' => 'Deals', 'expected_version' => $this->version($wbId)], $u['id'], $this->db);
        $cols = ['name' => $made['column']['id']];
        foreach ([
            ['Stage', 'single_select', ['options' => [['label' => 'Won', 'slot' => 3], ['label' => 'Lost', 'slot' => 1]]]],
            ['Amount', 'number', ['footer' => 'sum']], ['Div', 'number', []], ['Close', 'date', []], ['Done', 'checkbox', []],
        ] as [$name, $type, $extra]) {
            $cols[strtolower($name)] = sheetsCreateColumn($tid, ['name' => $name, 'col_type' => $type, 'expected_version' => $this->version($wbId)] + $extra, $u['id'], $this->db)['column']['id'];
        }
        $rows = ['acme' => $made['row']['id']];
        sheetsUpdateRow($rows['acme'], ['cells' => ['name' => 'Acme', 'stage' => 'Won', 'amount' => '12000.5', 'div' => '2', 'close' => '2026-11-30', 'done' => '1'], 'expected_version' => 1], $u['id'], $this->db);
        $rows['birch'] = sheetsCreateRow($tid, ['cells' => ['name' => 'Birch', 'stage' => 'Lost', 'amount' => '3400', 'div' => '0']], $u['id'], $this->db)['id'];
        $rows['cobalt'] = sheetsCreateRow($tid, ['cells' => ['name' => 'Cobalt', 'stage' => 'Won', 'amount' => '4200', 'div' => '1']], $u['id'], $this->db)['id'];
        $cols['ratio'] = sheetsCreateColumn($tid, ['name' => 'Ratio', 'col_type' => 'number', 'formula' => '= [Amount] / [Div]', 'expected_version' => $this->version($wbId)], $u['id'], $this->db)['column']['id'];
        sheetsSnapshotWorkbook($wbId, ['change_summary' => 'Seeded'], $u['id'], $this->db);
        return ['wb' => $wbId, 'table' => $tid, 'cols' => $cols, 'rows' => $rows];
    }

    /** A wide table: Name + 5 text columns and 6 rows (30 writable cells), no row writes since its last revision. */
    private function wide(array $u): array
    {
        $made = sheetsCreateWorkbookForUi($u['id'], 'Wide', $this->db);
        $wbId = $made['workbook']['id'];
        $tid = $made['table']['id'];
        $cols = [$made['column']['id']];
        for ($i = 1; $i <= 5; $i++) {
            $cols[] = sheetsCreateColumn($tid, ['name' => "C$i", 'expected_version' => $this->version($wbId)], $u['id'], $this->db)['column']['id'];
        }
        $rows = [$made['row']['id']];
        for ($i = 1; $i < 6; $i++) {
            $rows[] = sheetsCreateRow($tid, ['cells' => []], $u['id'], $this->db)['id'];
        }
        sheetsSnapshotWorkbook($wbId, ['change_summary' => 'Start'], $u['id'], $this->db);
        return ['wb' => $wbId, 'table' => $tid, 'cols' => $cols, 'rows' => $rows];
    }

    /** Batch updates filling $n cells (row-major) of the wide table with $value. */
    private function fill(array $w, int $n, string $value): array
    {
        $updates = [];
        foreach ($w['rows'] as $r => $rowId) {
            $cells = [];
            foreach ($w['cols'] as $c => $colId) {
                if ($r * count($w['cols']) + $c < $n) {
                    $cells[(string)$colId] = $value;
                }
            }
            if ($cells !== []) {
                $updates[] = ['row_id' => $rowId, 'expected_version' => sheetsRequireRow($rowId, $this->db)['version'], 'cells' => $cells];
            }
        }
        return $updates;
    }

    // ------------------------------------------------------------ the page (§5)

    public function testWorkbookPageRendersTheGridHooksAndLockedMarkup(): void
    {
        $u = $this->user();
        $s = $this->seed($u);
        $this->signIn($u);
        [$html, $redirect] = $this->page('admin/workbook.php', 'GET', ['id' => $s['wb'], 't' => 'table-1']);
        $this->assertNull($redirect);

        // §2.5 hooks.
        $this->assertStringContainsString('<section id="sheet-workbook" class="sheet-page" data-workbook-id="' . $s['wb'] . '"', $html);
        $this->assertStringContainsString('id="sheet-toolbar" class="sheet-toolbar" role="toolbar"', $html);
        $this->assertMatchesRegularExpression('#<table id="sheet-grid" class="sheet-grid" role="grid" data-table-id="' . $s['table'] . '" aria-rowcount="4" aria-colcount="8" aria-multiselectable="true"#', $html);
        $this->assertSame(1, substr_count($html, 'id="sheet-drawer"'));
        $this->assertSame(1, preg_match('#<div class="offcanvas offcanvas-end sheet-drawer" id="sheet-drawer".*?</div>\n</div>\n#s', $html, $drawer));
        $this->assertSame(3, preg_match_all('#role="tab" data-tab="(row|history|companion)"#', $drawer[0], $tabs));
        $this->assertSame(['row', 'history', 'companion'], $tabs[1]);
        $this->assertMatchesRegularExpression('#data-tab="companion"[^>]*aria-disabled="true">Companion is off</button>#', $drawer[0]);
        $this->assertStringNotContainsString('Ask ' . SHEETS_COMPANION_NAME, $html, 'companion off: no bubble label');
        $this->assertStringNotContainsString('sheet-companion-bubble', $html);

        // Header: title is an h1 (no Edit button), save state, Share, ⋯, + Row; toolbar words.
        $this->assertStringContainsString('<h1 id="sheet-title" class="sheet-workbook-title">Q4 pipeline</h1>', $html);
        $this->assertDoesNotMatchRegularExpression('#>\s*Edit\s*</(button|a)>#', $html, 'always editable: no Edit button');
        $this->assertStringContainsString('<span id="sheet-save-state" class="sheet-save-state" role="status" aria-live="polite">Saved</span>', $html);
        $this->assertStringContainsString('id="sheet-share-btn"', $html);
        $this->assertStringContainsString('>+ Row</button>', $html);
        $this->assertStringContainsString('aria-label="Undo cell edit"', $html);
        $this->assertStringContainsString('aria-label="Redo cell edit"', $html);
        $this->assertMatchesRegularExpression('#⋯</button>.*Name this version….*History.*Duplicate workbook.*dropdown-divider.*Move to Trash#s', $html);

        // Formula cells are read-only and an error cell is never blank (⚠ + message in title).
        $this->assertSame(1, preg_match('#<tr class="sheet-row"[^>]*data-row-id="' . $s['rows']['birch'] . '".*?</tr>#s', $html, $birch));
        $this->assertMatchesRegularExpression('#<td class="sheet-cell" role="gridcell" data-column-id="' . $s['cols']['ratio'] . '"[^>]*aria-readonly="true" data-error="1" title="Division by zero"[^>]*><span class="sheet-cell__err" aria-hidden="true">⚠</span>#', $birch[0]);
        $this->assertSame(1, preg_match('#<tr class="sheet-row"[^>]*data-row-id="' . $s['rows']['acme'] . '".*?</tr>#s', $html, $acme));
        $this->assertMatchesRegularExpression('#data-column-id="' . $s['cols']['ratio'] . '"[^>]*aria-readonly="true" data-error="0"[^>]*>6000.25</td>#', $acme[0]);
        $this->assertMatchesRegularExpression('#data-column-id="' . $s['cols']['amount'] . '" data-col-type="number"[^>]*aria-readonly="false"#', $acme[0]);
        // A1 is the active cell on load; chips carry their slot; checkbox is a real input.
        $this->assertMatchesRegularExpression('#data-column-id="' . $s['cols']['name'] . '"[^>]*aria-selected="true"[^>]*data-active="1"#', $acme[0]);
        $this->assertStringContainsString('<span class="sheet-opt" data-slot="3">Won</span>', $acme[0]);
        $this->assertMatchesRegularExpression('#<input type="checkbox" class="sheet-check"[^>]*aria-label="Done"[^>]* checked#', $acme[0]);
        // Header: letters by display order, glyphs, = for formula, accessible names.
        $this->assertStringContainsString('aria-label="Ratio, Number, formula"', $html);
        $this->assertMatchesRegularExpression('#<span class="sheet-col__letter" aria-hidden="true">G</span><span class="sheet-col__glyph" aria-hidden="true">=</span>#', $html);
        // Footer: row count (server-side); tabs; Table ▾ for mobile.
        $this->assertStringContainsString('<span id="sheet-rowcount" class="sheet-rowcount">3 rows</span>', $html);
        $this->assertMatchesRegularExpression('#<a class="sheet-tab" role="tab" href="/admin/workbook.php\?id=' . $s['wb'] . '&amp;t=table-1" data-table-id="' . $s['table'] . '" aria-selected="true"#', $html);
        $this->assertStringContainsString('<option value="new-table">New table</option>', $html);

        // Share modal: the three locked sentences, in order, "every column" bold + the muted sentence.
        $this->assertMatchesRegularExpression('#<li>Anyone with the link sees the current version of every table.</li>\s*'
            . '<li>Everyone with the link sees <strong>every column</strong>. <span class="sheet-muted">Hiding a column only hides it for you.</span></li>\s*'
            . '<li>Proposals and history are never shared.</li>#', $html);
        $this->assertMatchesRegularExpression('#Never</label>.*7 days</label>.*30 days</label>.*Create link#s', $html);

        // Scripts: same-origin, no inline script, the data island carries the first window.
        $this->assertStringContainsString('<script src="/assets/js/grid.js?v=', $html);
        $this->assertStringContainsString('<script src="/assets/js/grid-panels.js?v=', $html);
        $this->assertDoesNotMatchRegularExpression('#<script>#', $html);
        $d = $this->dataIsland($html);
        $this->assertSame([3, 3, false, null], [$d['total'], $d['matched'], $d['new'], $d['jump']]);
        $this->assertSame(['window' => 200, 'paste_rows' => 1000, 'large_change' => 20, 'undo_depth' => 100], $d['limits']);
        $this->assertSame('= [Amount] / [Div]', $d['columns'][6]['formula_display']);
        $this->assertSame(['Division by zero'], array_values($d['errors'][(string)$s['rows']['birch']]));
        $this->assertSame(['Deals'], array_column($d['tables'], 'name'));
        $this->assertSame(0, $d['tables'][0]['pending']);
    }

    public function testPersonalViewComesFromTheUrlAndIsNeverPersisted(): void
    {
        $u = $this->user();
        $s = $this->seed($u);
        $this->signIn($u);
        $before = [$this->version($s['wb']), $this->revisionSummaries($s['wb']), sheetsListColumns($s['table'], $this->db)];
        $html = $this->pageQs('admin/workbook.php', 'id=' . $s['wb'] . '&t=table-1&sort=-amount&f=stage:any:Won&hide=div,close,name,nope');

        $this->assertMatchesRegularExpression('#aria-rowcount="3"#', $html, '2 matched rows + header');
        $this->assertStringContainsString('aria-sort="descending"', $html);
        $this->assertStringNotContainsString('data-column-id="' . $s['cols']['div'] . '" data-col-type', $html, 'hidden for me');
        $this->assertStringContainsString('data-column-id="' . $s['cols']['name'] . '" data-col-type', $html, 'the first column cannot be hidden');
        $this->assertStringContainsString('>2 hidden</button>', $html);
        $this->assertStringContainsString('id="sheet-filter-chips"', $html);
        $this->assertStringContainsString('2 of 3 rows · <button type="button" class="btn btn-link btn-sm p-0 align-baseline" data-action="clear-filter">Clear filter</button>', $html);
        // Sorted 9→1 among Won: Acme (12000.5) then Cobalt (4200).
        $this->assertSame(2, preg_match_all('#<tr class="sheet-row"[^>]*data-row-id="(\d+)"#', $html, $ids));
        $this->assertSame([$s['rows']['acme'], $s['rows']['cobalt']], array_map('intval', $ids[1]));
        $d = $this->dataIsland($html);
        $this->assertSame(['sort' => '-amount', 'f' => ['stage:any:Won'], 'hide' => ['div', 'close'], 'dropped' => ['hide']], $d['view']);
        $ctx = json_decode(html_entity_decode((string)preg_replace("/.*data-companion-context='([^']*)'.*/s", '$1', $html), ENT_QUOTES), true);
        $this->assertTrue($ctx['filter_active'], 'only the boolean reaches the companion context');
        $this->assertStringNotContainsString('stage:any', json_encode($ctx));

        // Nothing about the view was written to the workbook.
        $this->assertSame($before, [$this->version($s['wb']), $this->revisionSummaries($s['wb']), sheetsListColumns($s['table'], $this->db)]);
        // Another user sees the stored order and every column.
        $bob = $this->user('bob');
        $this->signIn($bob);
        [$html] = $this->page('admin/workbook.php', 'GET', ['id' => $s['wb']]);
        $this->assertStringContainsString('aria-rowcount="4"', $html);
        $this->assertStringNotContainsString('aria-sort="descending"', $html);
        $this->assertStringNotContainsString('id="sheet-filter-chips"', $html);
    }

    public function testNewWorkbookSelectsA1AndFocusesTheTitle(): void
    {
        $u = $this->user();
        $made = sheetsCreateWorkbookForUi($u['id'], null, $this->db);
        $this->signIn($u);
        [$html] = $this->page('admin/workbook.php', 'GET', ['id' => $made['workbook']['id'], 'new' => '1']);
        $this->assertStringContainsString('<h1 id="sheet-title" class="sheet-workbook-title" hidden>Untitled workbook</h1>', $html);
        $this->assertMatchesRegularExpression('#<form id="sheet-title-form" class="sheet-title-form">#', $html);
        $this->assertMatchesRegularExpression('#<input id="sheet-title-input"[^>]* autofocus data-new="1">#', $html);
        $this->assertMatchesRegularExpression('#<td class="sheet-cell" role="gridcell" data-column-id="' . $made['column']['id'] . '"[^>]*aria-selected="true"[^>]*data-active="1"#', $html);
        $this->assertStringContainsString('value="A1"', $html, 'the name box shows A1');
        $this->assertTrue($this->dataIsland($html)['new']);
    }

    public function testTrashedWorkbookIsReadOnly(): void
    {
        $u = $this->user();
        $s = $this->seed($u);
        sheetsTrashWorkbook($s['wb'], $u['id'], null, $this->db);
        $this->signIn($u);
        [$html] = $this->page('admin/workbook.php', 'GET', ['id' => $s['wb'], 'new' => '1']);
        $this->assertStringContainsString('id="sheet-trash-banner"', $html);
        $this->assertMatchesRegularExpression('#<table id="sheet-grid"[^>]* aria-readonly="true"#', $html);
        $this->assertSame(0, preg_match('#aria-readonly="false"#', $html), 'every cell is read-only');
        foreach (['id="sheet-share-btn"', 'id="sheet-add-row"', 'id="sheet-col-add-btn"', 'sheet-row-add', 'data-bb="new"', 'sheet-tab__menu',
            'id="sheet-title-form"', 'id="sheet-share-modal"', 'data-wb-action="trash"', 'value="new-table"'] as $needle) {
            $this->assertStringNotContainsString($needle, $html, $needle);
        }
        $this->assertMatchesRegularExpression('#<input type="checkbox" class="sheet-check"[^>]* disabled#', $html);
        $this->assertTrue($this->dataIsland($html)['workbook']['trashed']);
        $this->assertFalse($this->dataIsland($html)['new'], '?new=1 is ignored in Trash');
    }

    public function testProposalsBannerSearchJumpAndNoTables(): void
    {
        $u = $this->user();
        $s = $this->seed($u);
        $bot = sheetsCreateUser(['username' => 'bot', 'email' => 'bot@example.com', 'account_type' => 'agent'], $this->db);
        sheetsSubmitProposal($bot, ['proposal_type' => 'cell_patch', 'workbook_id' => $s['wb'], 'table_id' => $s['table'], 'row_id' => $s['rows']['birch'],
            'base_version' => sheetsRequireRow($s['rows']['birch'], $this->db)['version'], 'cells' => ['name' => 'Birch & Co']], $this->db);
        $notes = sheetsCreateTable($s['wb'], ['name' => 'Notes', 'expected_version' => $this->version($s['wb'])], $u['id'], $this->db)['table'];
        $topic = sheetsCreateColumn($notes['id'], ['name' => 'Topic', 'expected_version' => $this->version($s['wb'])], $u['id'], $this->db)['column'];
        $note = sheetsCreateRow($notes['id'], ['cells' => ['topic' => 'Kickoff']], $u['id'], $this->db);
        $this->signIn($u);

        // ⌘K row hit: ?row= opens that row's table (whatever `t` says) and hands the jump to grid.js.
        [$html] = $this->page('admin/workbook.php', 'GET', ['id' => $s['wb'], 't' => 'table-1', 'row' => (string)$note['id'], 'col' => (string)$topic['id']]);
        $this->assertStringContainsString('<a id="sheet-proposals-banner" class="sheet-proposals-banner" href="/admin/proposals.php?wb=' . $s['wb'] . '">1 proposal for this workbook <span aria-hidden="true">→</span> Review</a>', $html);
        $d = $this->dataIsland($html);
        $this->assertSame($notes['id'], $d['table']['id']);
        $this->assertSame(['row_id' => $note['id'], 'column_id' => $topic['id']], $d['jump']);
        $this->assertSame(1, $d['pending_proposals']);
        $this->assertSame([1, 0], array_column($d['tables'], 'pending'));
        // A row of another workbook is ignored; an unknown `t` opens the first table.
        $other = sheetsCreateWorkbookForUi($u['id'], 'Other', $this->db);
        [$html] = $this->page('admin/workbook.php', 'GET', ['id' => $s['wb'], 't' => 'nope', 'row' => (string)$other['row']['id']]);
        $d = $this->dataIsland($html);
        $this->assertSame([$s['table'], null], [$d['table']['id'], $d['jump']]);

        // A workbook with no tables: the empty state; unknown workbook: 404 page.
        $empty = sheetsCreateWorkbook(['title' => 'Empty'], $u['id'], $this->db);
        [$html] = $this->page('admin/workbook.php', 'GET', ['id' => $empty['id']]);
        $this->assertStringContainsString('This workbook has no tables yet.', $html);
        $this->assertStringNotContainsString('id="sheet-grid"', $html);
        [$html] = $this->page('admin/workbook.php', 'GET', ['id' => '99999']);
        $this->assertStringContainsString('That workbook does not exist.', $html);
    }

    public function testPostActionsTrashDuplicateAndNameThisVersion(): void
    {
        $u = $this->user();
        $s = $this->seed($u);
        $this->signIn($u);

        // Name this version… (1–200 characters).
        [, $r] = $this->post('admin/workbook.php', ['action' => 'name_version', 'id' => (string)$s['wb'], 'note' => 'Before Q4 cleanup']);
        $this->assertSame('/admin/workbook.php?id=' . $s['wb'], $r->location);
        $v = $this->version($s['wb']);
        $this->assertSame(['Saved v' . $v . ' “Before Q4 cleanup”.'], $this->flashes());
        $this->assertSame('Before Q4 cleanup', $this->revisionSummaries($s['wb'])[$v]);
        unset($_SESSION['sheets_flash']);
        $this->post('admin/workbook.php', ['action' => 'name_version', 'id' => (string)$s['wb'], 'note' => '  ']);
        $this->assertSame(['Name the version in 1 to 200 characters.'], $this->flashes());
        unset($_SESSION['sheets_flash']);
        [, $r] = $this->post('admin/workbook.php', ['action' => 'name_version', 'id' => (string)$s['wb'], 'note' => 'x', 'return' => '/admin/workbook.php?id=' . $s['wb'] . '&t=table-1']);
        $this->assertSame('/admin/workbook.php?id=' . $s['wb'] . '&t=table-1', $r->location);
        unset($_SESSION['sheets_flash']);

        // Duplicate workbook: "{title} (copy)", every table/column/value, formulas re-keyed, then opens it.
        [, $r] = $this->post('admin/workbook.php', ['action' => 'duplicate', 'id' => (string)$s['wb']]);
        $this->assertSame(1, preg_match('#^/admin/workbook\.php\?id=(\d+)$#', $r->location, $m));
        $copy = sheetsRequireWorkbook((int)$m[1], false, $this->db);
        $this->assertSame(['Q4 pipeline (copy)', 1], [$copy['title'], $copy['version']]);
        $this->assertSame(['Duplicated from "Q4 pipeline"'], array_values($this->revisionSummaries($copy['id'])));
        $ct = sheetsListTables($copy['id'], $this->db)[0];
        $ccols = sheetsListColumns($ct['id'], $this->db);
        $this->assertSame(array_column(sheetsListColumns($s['table'], $this->db), 'name'), array_column($ccols, 'name'));
        $this->assertSame('= [Amount] / [Div]', sheetsFormulaDisplay($ccols[6]['formula'], $ccols));
        $this->assertStringNotContainsString('[#' . $s['cols']['amount'] . ']', $ccols[6]['formula'], 're-keyed to the copy');
        $crows = sheetsQueryRows($ct['id'], [], $this->db)['rows'];
        $this->assertSame(['Acme', 'Birch', 'Cobalt'], array_map(static fn(array $r): string => $r['cells'][$ccols[0]['id']], $crows));
        $this->assertSame('6000.25', $crows[0]['cells'][$ccols[6]['id']]);
        $this->assertSame('{"options":[{"label":"Won","slot":3},{"label":"Lost","slot":1}],"footer":null}', json_encode(['options' => $ccols[1]['options'], 'footer' => $ccols[1]['footer']]));
        $this->assertSame('sum', $ccols[2]['footer']);
        unset($_SESSION['sheets_flash']);

        // Move to Trash: back Home with an Undo toast; bad CSRF; unknown action; trashed → read-only error flash.
        [, $r] = $this->page('admin/workbook.php', 'POST', [], ['action' => 'trash', 'id' => (string)$s['wb'], 'csrf_token' => 'nope']);
        $this->assertSame(['Your session expired. Please try again.'], $this->flashes());
        unset($_SESSION['sheets_flash']);
        [, $r] = $this->post('admin/workbook.php', ['action' => 'trash', 'id' => (string)$s['wb']]);
        $this->assertSame('/admin/index.php', $r->location);
        $this->assertSame(['Moved “Q4 pipeline” to Trash.'], $this->flashes());
        $this->assertSame(['action' => 'restore_workbook', 'workbook_id' => $s['wb']], $_SESSION['sheets_flash'][0]['undo']['fields'] ?? null);
        $this->assertNotNull(sheetsRequireWorkbook($s['wb'], true, $this->db)['trashed_at']);
        unset($_SESSION['sheets_flash']);
        $this->post('admin/workbook.php', ['action' => 'nope', 'id' => (string)$copy['id']]);
        $this->assertSame(['Unknown action.'], $this->flashes());
        unset($_SESSION['sheets_flash']);
        $this->post('admin/workbook.php', ['action' => 'duplicate', 'id' => (string)$s['wb']]);
        $this->assertCount(1, $this->flashes(), 'a trashed workbook cannot be duplicated');
    }

    // ------------------------------------------------------------ grid helpers

    public function testWindowLocateCountsAndRenderHelpers(): void
    {
        $u = $this->user();
        $s = $this->seed($u);
        $w = sheetsGridWindow($s['table'], ['limit' => 2, 'offset' => 1], $this->db);
        $this->assertSame([3, 3, 1, 2], [$w['total'], $w['matched'], $w['offset'], $w['limit']]);
        $this->assertSame([$s['rows']['birch'], $s['rows']['cobalt']], array_column($w['rows'], 'id'));
        $this->assertSame([$s['rows']['birch'] => [$s['cols']['ratio'] => 'Division by zero']], $w['errors']);
        $ids = sheetsGridWindow($s['table'], ['row_ids' => [$s['rows']['cobalt'], 999999, $s['rows']['cobalt'], 'x']], $this->db);
        $this->assertSame([$s['rows']['cobalt']], array_column($ids['rows'], 'id'));
        $this->assertSame([], $ids['errors']);

        $this->assertSame(2, sheetsGridLocateRow($s['table'], $s['rows']['cobalt'], [], $this->db));
        $this->assertSame(0, sheetsGridLocateRow($s['table'], $s['rows']['acme'], ['sort' => '-div', 'f' => ['stage:any:Won']], $this->db), 'Acme (Div 2) sorts first by -div');
        $this->assertSame(1, sheetsGridLocateRow($s['table'], $s['rows']['cobalt'], ['sort' => '-div', 'f' => ['stage:any:Won']], $this->db));
        $this->assertNull(sheetsGridLocateRow($s['table'], $s['rows']['birch'], ['f' => ['stage:any:Won']], $this->db), 'hidden by the filter');
        try {
            sheetsGridLocateRow($s['table'], 999999, [], $this->db);
            $this->fail('unknown row');
        } catch (SheetsNotFoundException $e) {
            $this->assertSame('row.not_found', $e->errorCode);
        }

        $this->assertSame(3, sheetsColumnValueCount($s['cols']['amount'], $this->db));
        $this->assertSame(1, sheetsColumnValueCount($s['cols']['done'], $this->db), 'checkbox counts checked');
        $this->assertSame(1, sheetsColumnValueCount($s['cols']['close'], $this->db));

        $cols = sheetsListColumns($s['table'], $this->db);
        $this->assertSame(['sort' => null, 'f' => [], 'hide' => [], 'dropped' => ['sort', 'f']], sheetsGridView($cols, 'sort=nope&f=nope:eq:1'));
        $this->assertSame(['sort' => 'name', 'f' => ['amount:gt:5'], 'hide' => ['div'], 'dropped' => []], sheetsGridView($cols, 'sort=name&f=amount:gt:5&f=amount:lt:2&hide=div,div'));
        $this->assertSame(['A', 'Z', 'AA', 'AZ', 'BA'], array_map('sheetsColumnLetter', [0, 25, 26, 51, 52]));
        $this->assertSame('Stage, Select', sheetsColumnAccessibleName($cols[1]));
        $this->assertSame('paste into Deals', sheetsBatchOperationLabel('paste', 'Deals'));
        $this->assertSame('clearing cells in Deals', sheetsBatchOperationLabel('cut', 'Deals'));

        // Rendering escapes values; text newlines show as ↵; select with an unknown label falls back to slot 1.
        $this->assertSame('a&lt;b↵c', sheetsGridCellInner($cols[0], "a<b\nc", null, false));
        $this->assertSame('<span class="sheet-opt" data-slot="1">Gone</span>', sheetsGridCellInner($cols[1], 'Gone', null, false));
        $this->assertSame('', sheetsGridCellInner($cols[1], '', null, false));
        $this->assertSame('12000.5', sheetsGridCellInner($cols[2], '12000.5', null, false));

        // The lease line names the OTHER holder only.
        $bob = $this->user('bob');
        sheetsAcquireLease($s['wb'], $bob['id'], false, $this->db);
        $wb = sheetsRequireWorkbook($s['wb'], false, $this->db);
        $this->assertSame('Bob', sheetsLeaseLineName($wb, $u['id'], $this->db));
        $this->assertNull(sheetsLeaseLineName($wb, $bob['id'], $this->db));
        $this->signIn($u);
        [$html] = $this->page('admin/workbook.php', 'GET', ['id' => $s['wb']]);
        $this->assertStringContainsString('<span id="sheet-lease-line" class="sheet-lease-line">Bob is editing</span>', $html);
    }

    // ------------------------------------------------------------ paste / clear (§5.5) + B5

    public function testBatchPasteCutsBeforeOnlyAboveTwentyChangedCellsWithRowWrites(): void
    {
        $u = $this->user();
        $w = $this->wide($u);
        $v0 = $this->version($w['wb']);

        // No row writes since the latest revision: a large paste is already covered, nothing is cut.
        $out = sheetsBatchWriteRows($w['table'], ['operation' => 'paste', 'updates' => $this->fill($w, 24, 'a')], $u['id'], $this->db);
        $this->assertSame([24, null, $v0], [$out['changed_cells'], $out['revision_before'], $out['workbook']['version']], 'row writes never bump the workbook');

        // Now row writes exist: 20 changed cells is not "more than 20" → no cut; 21 cuts "Before paste into Wide".
        $out = sheetsBatchWriteRows($w['table'], ['operation' => 'paste', 'updates' => $this->fill($w, 20, 'b')], $u['id'], $this->db);
        $this->assertNull($out['revision_before']);
        $out = sheetsBatchWriteRows($w['table'], ['operation' => 'paste', 'updates' => $this->fill($w, 21, 'c'),
            'creates' => [['cells' => [(string)$w['cols'][0] => 'new row']]]], $u['id'], $this->db);
        $this->assertSame(21, $out['changed_cells'], 'new rows do not count towards the 20');
        $this->assertSame(['Before paste into Table 1', $v0 + 1], [$out['revision_before']['change_summary'], $out['revision_before']['version']]);
        $this->assertSame($v0 + 1, $out['workbook']['version']);
        $this->assertCount(1, $out['created']);
        $this->assertSame('new row', $out['created'][0]['cells'][$w['cols'][0]]);
        // The "before" snapshot holds the values from BEFORE the paste ("b" in the first cell, not "c").
        $snap = sheetsGetRevision($w['wb'], $v0 + 1, true, $this->db)['snapshot'];
        $this->assertSame('b', $snap['tables'][0]['rows'][0]['cells'][$w['cols'][0]]);

        // Clearing > 20 cells: "Before clearing cells in Wide".
        $out = sheetsBatchWriteRows($w['table'], ['operation' => 'clear', 'updates' => $this->fill($w, 21, '')], $u['id'], $this->db);
        $this->assertSame('Before clearing cells in Table 1', $out['revision_before']['change_summary']);
        // Undo never cuts, however large.
        $out = sheetsBatchWriteRows($w['table'], ['operation' => 'undo', 'updates' => $this->fill($w, 24, 'u')], $u['id'], $this->db);
        $this->assertNull($out['revision_before']);
        // Unchanged rows are left alone (no version bump).
        $row = sheetsRequireRow($w['rows'][0], $this->db);
        $out = sheetsBatchWriteRows($w['table'], ['operation' => 'paste', 'updates' => [['row_id' => $row['id'], 'expected_version' => $row['version'], 'cells' => [(string)$w['cols'][0] => 'u']]]], $u['id'], $this->db);
        $this->assertSame([[], 0], [$out['rows'], $out['changed_cells']]);
        $this->assertSame($row['version'], sheetsRequireRow($row['id'], $this->db)['version']);
    }

    public function testBatchWriteConflictsValidationAndFormulaColumns(): void
    {
        $u = $this->user();
        $s = $this->seed($u);
        $acme = sheetsRequireRow($s['rows']['acme'], $this->db);
        $birch = sheetsRequireRow($s['rows']['birch'], $this->db);
        $out = sheetsBatchWriteRows($s['table'], ['operation' => 'paste', 'updates' => [
            ['row_id' => $acme['id'], 'expected_version' => $acme['version'] - 1, 'cells' => ['amount' => '1']],
            ['row_id' => $birch['id'], 'expected_version' => $birch['version'], 'cells' => ['div' => '4']],
        ]], $u['id'], $this->db);
        $this->assertSame([$acme['id']], array_column($out['conflicts'], 'row_id'), 'a stale row is reported, not written');
        $this->assertSame('12000.5', sheetsRequireRow($acme['id'], $this->db)['cells'][$s['cols']['amount']]);
        $this->assertSame('850', $out['rows'][0]['cells'][$s['cols']['ratio']], 'formulas recompute');
        $this->assertSame([], $out['errors'], 'the error is gone');

        $bad = [
            [['operation' => 'paste', 'updates' => [['row_id' => $acme['id'], 'expected_version' => $acme['version'], 'cells' => ['ratio' => '1']]]], 'formula.read_only'],
            [['operation' => 'paste', 'updates' => [['row_id' => $acme['id'], 'expected_version' => $acme['version'], 'cells' => ['amount' => 'lots']]]], null],
            [['operation' => 'nope', 'updates' => [['row_id' => 1]]], 'validation.invalid_operation'],
            [['operation' => 'paste', 'updates' => 'x'], 'validation.invalid_batch'],
            [['operation' => 'paste'], 'validation.no_changes'],
            [['operation' => 'clear', 'creates' => [['cells' => []]]], 'validation.invalid_batch'],
            [['operation' => 'paste', 'updates' => [['row_id' => $acme['id'], 'expected_version' => 1, 'cells' => []], ['row_id' => $acme['id'], 'expected_version' => 1, 'cells' => []]]], 'validation.invalid_batch'],
            [['operation' => 'paste', 'creates' => array_fill(0, 1001, ['cells' => []])], 'paste.too_many_rows'],
        ];
        foreach ($bad as [$in, $code]) {
            try {
                sheetsBatchWriteRows($s['table'], $in, $u['id'], $this->db);
                $this->fail('expected a validation error for ' . json_encode($code));
            } catch (SheetsValidationException $e) {
                if ($code !== null) {
                    $this->assertSame($code, $e->errorCode);
                }
                if ($code === 'paste.too_many_rows') {
                    $this->assertSame('Paste up to 1,000 rows at a time — use Import CSV for more.', $e->getMessage());
                }
            }
        }
        try {
            sheetsBatchWriteRows($s['table'], ['operation' => 'edit', 'updates' => [['row_id' => 999999, 'expected_version' => 1, 'cells' => ['amount' => '1']]]], $u['id'], $this->db);
            $this->fail('unknown row');
        } catch (SheetsNotFoundException $e) {
            $this->assertSame('row.not_found', $e->errorCode);
        }
    }

    public function testDeleteRowsDryRunConflictsAndBeforeCut(): void
    {
        $u = $this->user();
        $s = $this->seed($u);
        $bot = sheetsCreateUser(['username' => 'bot', 'email' => 'bot@example.com', 'account_type' => 'agent'], $this->db);
        $birch = sheetsRequireRow($s['rows']['birch'], $this->db);
        sheetsSubmitProposal($bot, ['proposal_type' => 'cell_patch', 'workbook_id' => $s['wb'], 'table_id' => $s['table'], 'row_id' => $birch['id'],
            'base_version' => $birch['version'], 'cells' => ['name' => 'B2']], $this->db);
        $sel = fn (string ...$names): array => array_map(fn (string $n): array => ['row_id' => $s['rows'][$n], 'expected_version' => sheetsRequireRow($s['rows'][$n], $this->db)['version']], $names);

        $dry = sheetsDeleteRows($s['table'], ['rows' => $sel('acme', 'birch'), 'dry_run' => true], $u['id'], $this->db);
        $this->assertSame([0, 1, true, null], [$dry['deleted'], $dry['pending_proposals'], $dry['dry_run'], $dry['revision_before']]);
        $this->assertCount(3, sheetsQueryRows($s['table'], [], $this->db)['rows']);

        $stale = $sel('acme', 'cobalt');
        $stale[1]['expected_version']--;
        try {
            sheetsDeleteRows($s['table'], ['rows' => $stale], $u['id'], $this->db);
            $this->fail('stale');
        } catch (SheetsConflictException $e) {
            $this->assertSame('row.version_conflict', $e->errorCode);
        }
        $this->assertCount(3, sheetsQueryRows($s['table'], [], $this->db)['rows'], 'all or nothing');

        // One row: no cut. Edits since the latest revision + several rows: "Before deleting 2 rows from Deals".
        $one = sheetsDeleteRows($s['table'], ['rows' => $sel('cobalt')], $u['id'], $this->db);
        $this->assertSame([1, null], [$one['deleted'], $one['revision_before']]);
        $v = $this->version($s['wb']);
        $two = sheetsDeleteRows($s['table'], ['rows' => $sel('acme', 'birch')], $u['id'], $this->db);
        $this->assertSame(2, $two['deleted']);
        $this->assertSame(['Before deleting 2 rows from Deals', $v + 1], [$two['revision_before']['change_summary'], $two['revision_before']['version']]);
        $this->assertSame([], sheetsQueryRows($s['table'], [], $this->db)['rows']);
        $this->assertSame(['Acme', 'Birch'], array_map(static fn(array $r): string => $r['cells'][$s['cols']['name']], $two['rows']));
        $this->assertSame(0, sheetsPendingProposalsForWorkbook($s['wb'], $this->db), 'B6: deleting the row discards its proposals');

        foreach ([[], ['rows' => [['row_id' => 0]]], ['rows' => 'x']] as $in) {
            try {
                sheetsDeleteRows($s['table'], $in, $u['id'], $this->db);
                $this->fail('invalid');
            } catch (SheetsValidationException $e) {
                $this->assertSame('validation.invalid_rows', $e->errorCode);
            }
        }
        try {
            sheetsDeleteRows($s['table'], ['rows' => [['row_id' => 999999, 'expected_version' => 1]]], $u['id'], $this->db);
            $this->fail('unknown');
        } catch (SheetsNotFoundException) {
            $this->assertTrue(true);
        }
    }

    public function testColumnDeleteCutsBeforeAndRestoreLabelCountsIt(): void
    {
        $u = $this->user();
        $s = $this->seed($u);
        $this->signIn($u);
        // No edits since "Seeded": restore lands at v{n+1}.
        [$frag] = $this->page('admin/history.php', 'GET', ['wb' => $s['wb'], 'fragment' => 'diff', 'a' => '1']);
        $this->assertStringContainsString('Restore as v' . ($this->version($s['wb']) + 1) . '</button>', $frag);

        // A cell edit, then the restore label accounts for the "Before restoring" cut: v{n+2}.
        sheetsUpdateRow($s['rows']['cobalt'], ['cells' => ['amount' => '4300'], 'expected_version' => sheetsRequireRow($s['rows']['cobalt'], $this->db)['version']], $u['id'], $this->db);
        [$frag] = $this->page('admin/history.php', 'GET', ['wb' => $s['wb'], 'fragment' => 'diff', 'a' => '1']);
        $this->assertStringContainsString('Restore as v' . ($this->version($s['wb']) + 2) . '</button>', $frag);

        // Column delete after that edit: "Before deleting column Close" first, then the delete's own revision.
        $v = $this->version($s['wb']);
        $out = sheetsDeleteColumn($s['cols']['close'], ['expected_version' => $v], $u['id'], $this->db);
        $this->assertSame(['Before deleting column Close', $v + 1], [$out['revision_before']['change_summary'], $out['revision_before']['version']]);
        $this->assertSame($v + 2, $out['workbook']['version']);
        $revs = $this->revisionSummaries($s['wb']);
        $this->assertSame('Before deleting column Close', $revs[$v + 1]);
        $this->assertStringContainsString('Close', $revs[$v + 2]);
        $before = sheetsGetRevision($s['wb'], $v + 1, true, $this->db)['snapshot'];
        $this->assertContains('Close', array_column($before['tables'][0]['columns'], 'name'));
    }

    public function testSessionEndCutsEditedCellsAndReleasesTheLease(): void
    {
        $u = $this->user();
        $s = $this->seed($u);
        $none = sheetsEndEditSession($s['wb'], $u['id'], $this->db);
        $this->assertNull($none['revision'], 'nothing edited since the latest revision');

        sheetsAcquireLease($s['wb'], $u['id'], false, $this->db);
        $acme = sheetsRequireRow($s['rows']['acme'], $this->db);
        sheetsUpdateRow($acme['id'], ['cells' => ['name' => 'Acme Corp', 'amount' => '1'], 'expected_version' => $acme['version']], $u['id'], $this->db);
        $v = $this->version($s['wb']);
        $out = sheetsEndEditSession($s['wb'], $u['id'], $this->db);
        // Name + Amount + the recomputed Ratio.
        $this->assertSame(['Edited 3 cells in Deals', $v + 1], [$out['revision']['change_summary'], $out['revision']['version']]);
        $this->assertFalse($out['workbook']['lease']['active'], 'the session is over: the lease is released');
        $this->assertNull(sheetsEndEditSession($s['wb'], $u['id'], $this->db)['revision'], 'idempotent');

        // Two tables edited: "Edited {n} cells in 2 tables".
        $notes = sheetsCreateTable($s['wb'], ['name' => 'Notes', 'expected_version' => $this->version($s['wb'])], $u['id'], $this->db)['table'];
        sheetsCreateColumn($notes['id'], ['name' => 'Topic', 'expected_version' => $this->version($s['wb'])], $u['id'], $this->db);
        sheetsCreateRow($notes['id'], ['cells' => ['topic' => 'Kickoff']], $u['id'], $this->db);
        $cobalt = sheetsRequireRow($s['rows']['cobalt'], $this->db);
        sheetsUpdateRow($cobalt['id'], ['cells' => ['done' => '1'], 'expected_version' => $cobalt['version']], $u['id'], $this->db);
        $this->assertSame('Edited 2 cells in 2 tables', sheetsEndEditSession($s['wb'], $u['id'], $this->db)['revision']['change_summary']);

        $this->assertSame(['Deals' => 1], sheetsCountChangedCells(
            ['tables' => [['id' => 1, 'name' => 'Deals', 'rows' => [['id' => 5, 'cells' => [1 => 'a', 2 => '']]]]]],
            ['tables' => [['id' => 1, 'name' => 'Deals', 'rows' => [['id' => 5, 'cells' => [1 => 'b']]]]]]
        ));
        $this->assertSame([], sheetsCountChangedCells([], ['tables' => [['id' => 1, 'name' => 'T', 'rows' => [['id' => 1, 'cells' => [1 => '']]]]]]));
        $this->assertSame(['T' => 1], sheetsCountChangedCells(['tables' => [['id' => 1, 'name' => 'T', 'rows' => [['id' => 1, 'cells' => [1 => 'x']]]]]], ['tables' => [['id' => 1, 'name' => 'T', 'rows' => []]]]));

        sheetsTrashWorkbook($s['wb'], $u['id'], null, $this->db);
        $this->expectException(SheetsConflictException::class);
        sheetsEndEditSession($s['wb'], $u['id'], $this->db);
    }

    // ------------------------------------------------------------ export.php (§7.2)

    public function testExportPageDownloadsCsvAllOrShownRows(): void
    {
        $u = $this->user();
        $s = $this->seed($u);
        $this->signIn($u);
        $res = $this->download('wb=' . $s['wb'] . '&t=table-1');
        $this->assertSame(200, $res->status);
        $this->assertSame('text/csv; charset=utf-8', $res->extraHeaders['Content-Type']);
        $this->assertMatchesRegularExpression('#^attachment; filename="[a-z0-9-]+\.csv"$#', $res->extraHeaders['Content-Disposition']);
        $lines = preg_split('/\r?\n/', trim((string)$res->body));
        $this->assertSame('Name,Stage,Amount,Div,Close,Done,Ratio', ltrim($lines[0], "\u{FEFF}"));
        $this->assertCount(4, $lines);
        $this->assertStringStartsWith('Acme,Won,12000.5,2,2026-11-30', $lines[1]);

        // Export {n} shown rows: the personal filter, sort and hide.
        $res = $this->download('wb=' . $s['wb'] . '&t=table-1&shown=1&sort=-amount&f=stage:any:Won&hide=div,close');
        $lines = preg_split('/\r?\n/', trim((string)$res->body));
        $this->assertSame('Name,Stage,Amount,Done,Ratio', ltrim($lines[0], "\u{FEFF}"));
        $this->assertCount(3, $lines);
        $this->assertStringStartsWith('Acme,', $lines[1]);
        $this->assertStringStartsWith('Cobalt,', $lines[2]);
        // The default table is the first one.
        $this->assertSame(200, $this->download('wb=' . $s['wb'])->status);
        $logs = $this->db->query("SELECT COUNT(*) FROM audit_logs WHERE action = 'table.export_csv'")->fetchColumn();
        $this->assertSame(3, (int)$logs);

        // Errors go back to the workbook as a flash.
        foreach (['wb=' . $s['wb'] . '&t=nope' => 'That table does not exist.', 'wb=99999' => 'That workbook does not exist.',
            'wb=' . $s['wb'] . '&t=table-1&shown=1&hide=name' => null] as $qs => $msg) {
            unset($_SESSION['sheets_flash']);
            $r = $this->download($qs);
            $this->assertInstanceOf(SheetsPageRedirect::class, $r, $qs);
            $this->assertSame(303, $r->status);
            if ($msg !== null) {
                $this->assertSame([$msg], $this->flashes());
            }
        }
    }

    private function download(string $qs): SheetsApiResponse|SheetsPageRedirect
    {
        parse_str($qs, $get);
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['QUERY_STRING'] = $qs;
        $_SERVER['REQUEST_URI'] = '/admin/export.php?' . $qs;
        $_GET = $get;
        ob_start();
        try {
            include $this->publicDir . '/admin/export.php';
        } catch (SheetsApiResponse | SheetsPageRedirect $r) {
            return $r;
        } finally {
            ob_end_clean();
        }
        $this->fail('export.php neither downloaded nor redirected');
    }
}
