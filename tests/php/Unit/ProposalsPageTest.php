<?php
declare(strict_types=1);

namespace SanctumSheets\Tests\Unit;

use PDO;
use SanctumSheets\Tests\TestCase;
use SheetsConflictException;
use SheetsPageRedirect;
use SheetsValidationException;

/**
 * P5-3: the Proposals inbox (§9), Edit & Accept on the record card (§5.12) and the Agents screen (§11), rendered
 * in-process. One card at a time; no bulk anything (§9.4).
 */
final class ProposalsPageTest extends TestCase
{
    private PDO $db;
    private string $publicDir;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../../public/includes/proposals_ui.php';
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

    private function user(string $name = 'mark', string $role = 'admin'): array
    {
        return sheetsCreateUser(['username' => $name, 'email' => "$name@example.com", 'password' => 'password-123', 'display_name' => ucfirst($name), 'role' => $role], $this->db);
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

    /** proposals.php POST → [status, decoded JSON]. */
    private function act(array $post, bool $csrf = true): array
    {
        [$out] = $this->page('admin/proposals.php', 'POST', [], $post + ($csrf ? ['csrf_token' => sheetsCsrfToken()] : []));
        $body = json_decode($out, true);
        $this->assertIsArray($body, $out);
        return [$GLOBALS['__sheets_page_status'] ?? 200, $body];
    }

    private function signIn(array $user): void
    {
        $_SESSION['sheets_user_id'] = $user['id'];
        unset($_SESSION['sheets_flash']);
    }

    private function contextFrom(string $html): array
    {
        $this->assertSame(1, preg_match("/<main id=\"sheet-main\"[^>]*data-companion-context='([^']*)'/", $html, $m));
        return json_decode(html_entity_decode($m[1], ENT_QUOTES), true);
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

    /**
     * "Q4 pipeline" / Deals: Name (text), Close (date), Probability (number), Signed (checkbox); rows Acme renewal and
     * Birch. @return array{wb:int,table:int,cols:array<string,int>,acme:int,birch:int}
     */
    private function workbook(array $u): array
    {
        $made = sheetsCreateWorkbookForUi($u['id'], 'Q4 pipeline', $this->db);
        $wb = $made['workbook']['id'];
        $t = $made['table']['id'];
        sheetsUpdateTable($t, ['name' => 'Deals', 'expected_version' => $this->version($wb)], $u['id'], $this->db);
        $cols = ['name' => $made['column']['id']];
        foreach ([['Close', 'date'], ['Probability', 'number'], ['Signed', 'checkbox']] as [$n, $ty]) {
            $cols[strtolower($n)] = sheetsCreateColumn($t, ['name' => $n, 'col_type' => $ty, 'expected_version' => $this->version($wb)], $u['id'], $this->db)['column']['id'];
        }
        sheetsUpdateRow($made['row']['id'], ['cells' => ['name' => 'Acme renewal', 'close' => '2026-11-30', 'probability' => '0.6'], 'expected_version' => 1], $u['id'], $this->db);
        $birch = sheetsCreateRow($t, ['cells' => ['name' => 'Birch', 'probability' => '0.1']], $u['id'], $this->db);
        return ['wb' => $wb, 'table' => $t, 'cols' => $cols, 'acme' => $made['row']['id'], 'birch' => $birch['id']];
    }

    private function propose(array $agent, array $s, ?int $rowId, array $cells, string $type = 'cell_patch', string $rationale = ''): array
    {
        $in = ['proposal_type' => $type, 'workbook_id' => $s['wb'], 'table_id' => $s['table'], 'cells' => $cells, 'rationale' => $rationale];
        if ($rowId !== null) {
            $in += ['row_id' => $rowId, 'base_version' => sheetsRequireRow($rowId, $this->db)['version']];
        }
        return sheetsSubmitProposal($agent, $in, $this->db);
    }

    private function card(string $html, int $id): string
    {
        $this->assertSame(1, preg_match('#<article class="sheet-proposal"[^>]*data-proposal-id="' . $id . '".*?</article>#s', $html, $m), "card $id");
        return $m[0];
    }

    // ------------------------------------------------------------ Proposals page (§9.1)

    public function testEmptyStateLinksToAgentsAndHasNoBulkControls(): void
    {
        $u = $this->user();
        $this->signIn($u);
        [$html] = $this->page('admin/proposals.php');
        $this->assertStringContainsString('<h1 class="page-header__title">Proposals</h1>', $html);
        $this->assertStringContainsString('<p class="page-header__subtitle sheet-muted" data-proposals-count>0 waiting</p>', $html);
        $this->assertStringContainsString('<p class="sheet-empty sheet-proposals-empty" data-empty="proposals">No proposals waiting. Agents\' suggested changes show up here. <a href="/admin/agents.php">Agents</a></p>', $html);
        $this->assertStringContainsString('<summary>Decided in the last 7 days (0)</summary>', $html);
        $this->assertStringNotContainsString('<article class="sheet-proposal"', $html);
        $this->assertSame('proposals', $this->contextFrom($html)['page']);
        $this->assertStringContainsString('<script src="/assets/js/proposals.js?v=1"></script>', $html);
        $this->assertStringNotContainsString('sheet-companion-bubble', $html);
    }

    public function testCardsForCellsRowAndNewRowWithHooksDiffAndActions(): void
    {
        $u = $this->user();
        $scout = $this->agent('scout');
        $s = $this->workbook($u);
        $long = str_repeat('Close date moved per the customer’s email. ', 6);
        $cells = $this->propose($scout, $s, $s['acme'], ['close' => '2026-12-15', 'probability' => '0.8'], 'cell_patch', $long);
        $row = $this->propose($scout, $s, $s['birch'], ['signed' => '1'], 'row_patch');
        $new = $this->propose($scout, $s, null, ['name' => 'Cobalt', 'probability' => '0.5'], 'row_patch');
        $this->signIn($u);
        [$html] = $this->page('admin/proposals.php');

        $this->assertStringContainsString('data-proposals-count>3 waiting</p>', $html);
        $this->assertStringContainsString('data-empty="proposals" hidden>', $html);
        // Oldest first (a queue).
        $this->assertLessThan(strpos($html, 'data-proposal-id="' . $row['id'] . '"'), strpos($html, 'data-proposal-id="' . $cells['id'] . '"'));
        $this->assertLessThan(strpos($html, 'data-proposal-id="' . $new['id'] . '"'), strpos($html, 'data-proposal-id="' . $row['id'] . '"'));
        $this->assertSame($cells['id'], $this->contextFrom($html)['focused_proposal_id']);

        $c = $this->card($html, $cells['id']);
        $this->assertMatchesRegularExpression('#^<article class="sheet-proposal" tabindex="0" data-proposal-id="' . $cells['id'] . '" data-proposal-type="cell_patch" data-kind="cells" data-workbook-id="' . $s['wb'] . '" data-table-id="' . $s['table'] . '" data-row-id="' . $s['acme'] . '" data-base-version="\d+" data-stale="0"#', $c);
        $this->assertStringContainsString('<span class="sheet-proposal__type">± Cells</span> · <span class="sheet-proposal__agent">Scout</span><span class="sheet-agent-chip">Agent</span> · <time', $c);
        $this->assertMatchesRegularExpression('#<span class="sheet-proposal__base">based on row v\d+</span>#', $c);
        $this->assertStringContainsString('<a href="/admin/workbook.php?id=' . $s['wb'] . '&amp;row=' . $s['acme'] . '">→ Q4 pipeline / Deals · “Acme renewal”</a>', $c);
        // Rationale: one line, ≤ 140 characters, full text in title.
        $this->assertSame(1, preg_match('#<p class="sheet-proposal__rationale" title="([^"]*)">“([^<]*)”</p>#', $c, $m));
        $this->assertSame(trim($long), html_entity_decode($m[1], ENT_QUOTES));
        $this->assertSame(140, mb_strlen(html_entity_decode($m[2], ENT_QUOTES)));
        $this->assertStringEndsWith('…', html_entity_decode($m[2], ENT_QUOTES));
        // Diff: Column · − old · + new, §8.4 hooks.
        $this->assertStringContainsString('<table class="table sheet-diff sheet-diff--proposal" data-lines="2">', $c);
        $this->assertMatchesRegularExpression('#<tr class="sheet-diff__row" data-op="chg" data-kind="cell"><td class="sheet-diff__col">Close</td><td class="sheet-diff__del">.*?−</span> 2026-11-30</td><td class="sheet-diff__add">.*?\+</span> 2026-12-15</td></tr>#', $c);
        $this->assertStringContainsString('<td class="sheet-diff__col">Probability</td>', $c);
        $this->assertStringNotContainsString('Show all', $c);
        // Actions: Accept primary · Edit & Accept outline · Reject text.
        $this->assertStringContainsString('<button type="button" class="btn btn-primary btn-sm" data-proposal-action="accept" aria-keyshortcuts="A" title="Accept (A)">Accept</button>', $c);
        $this->assertStringContainsString('<a class="btn btn-outline-secondary btn-sm" data-proposal-action="edit" aria-keyshortcuts="E" title="Edit &amp; Accept (E)" href="/admin/workbook.php?id=' . $s['wb'] . '&amp;proposal=' . $cells['id'] . '">Edit &amp; Accept</a>', $c);
        $this->assertStringContainsString('<button type="button" class="btn btn-link btn-sm sheet-proposal__reject" data-proposal-action="reject" aria-keyshortcuts="R" title="Reject (R)">Reject</button>', $c);
        $this->assertStringContainsString('data-stale-line hidden>', $c);

        $r = $this->card($html, $row['id']);
        $this->assertStringContainsString('data-proposal-type="row_patch" data-kind="row"', $r);
        $this->assertStringContainsString('<span class="sheet-proposal__type">± Row</span>', $r);
        $this->assertStringContainsString('→ Q4 pipeline / Deals · “Birch”', $r);
        $this->assertStringContainsString('<td class="sheet-diff__col">Signed</td><td class="sheet-diff__del"><span class="visually-hidden">before: </span><span class="sheet-diff__glyph" aria-hidden="true">−</span> FALSE</td><td class="sheet-diff__add"><span class="visually-hidden">after: </span><span class="sheet-diff__glyph" aria-hidden="true">+</span> TRUE</td>', $r);
        $this->assertStringNotContainsString('sheet-proposal__rationale', $r, 'rationale omitted when empty');

        $n = $this->card($html, $new['id']);
        $this->assertStringContainsString('data-proposal-type="row_patch" data-kind="new_row" data-workbook-id="' . $s['wb'] . '" data-table-id="' . $s['table'] . '" data-row-id="" data-base-version="0"', $n);
        $this->assertStringContainsString('<span class="sheet-proposal__type">＋ Row</span>', $n);
        $this->assertStringNotContainsString('based on row', $n, '＋ Row omits based on');
        $this->assertStringContainsString('<a href="/admin/workbook.php?id=' . $s['wb'] . '&amp;t=table-1">→ Q4 pipeline / Deals · new row</a>', $n);
        $this->assertStringContainsString('<tr class="sheet-diff__row" data-op="add" data-kind="cell"><td class="sheet-diff__col">Name</td><td class="sheet-diff__del"></td><td class="sheet-diff__add"><span class="visually-hidden">after: </span><span class="sheet-diff__glyph" aria-hidden="true">+</span> Cobalt</td></tr>', $n);

        // Only the three card types, no grid markers, no bulk anything (§9.4).
        $this->assertSame(3, substr_count($html, '<article class="sheet-proposal"'));
        foreach (['type="checkbox"', 'Accept all', 'Reject all', 'Select all', 'select-all', 'data-bulk', 'multiple'] as $bulk) {
            $this->assertStringNotContainsString($bulk, $html, "no bulk control: $bulk");
        }
        $this->assertStringContainsString('J / K move between cards · A Accept · E Edit &amp; Accept · R Reject', $html);
        [$wbHtml] = $this->page('admin/workbook.php', 'GET', ['id' => $s['wb']]);
        $this->assertSame(1, preg_match('#<table id="sheet-grid".*?</table>#s', $wbHtml, $grid));
        $this->assertStringNotContainsString('proposal', strtolower($grid[0]), 'no proposal markers on grid cells');
    }

    public function testLongDiffClampsAtTwelveLinesWithShowAll(): void
    {
        $u = $this->user();
        $scout = $this->agent();
        $s = $this->workbook($u);
        $cells = [];
        for ($i = 1; $i <= 13; $i++) {
            $id = sheetsCreateColumn($s['table'], ['name' => "Note $i", 'expected_version' => $this->version($s['wb'])], $u['id'], $this->db)['column']['id'];
            $cells[$id] = "value $i";
        }
        $p = $this->propose($scout, $s, $s['acme'], $cells);
        $this->signIn($u);
        [$html] = $this->page('admin/proposals.php');
        $c = $this->card($html, $p['id']);
        $this->assertSame(13, substr_count($c, '<tr class="sheet-diff__row"'));
        $this->assertSame(1, substr_count($c, ' hidden data-clamped="1"'));
        $this->assertStringContainsString('<button type="button" class="btn btn-link btn-sm sheet-proposal__more" data-show-all aria-expanded="false">Show all 13</button>', $c);
    }

    public function testStaleCardDisablesAcceptOnlyAndLeaseNeverDisables(): void
    {
        $u = $this->user();
        $priya = $this->user('priya', 'member');
        $scout = $this->agent();
        $s = $this->workbook($u);
        $p = $this->propose($scout, $s, $s['acme'], ['close' => '2026-12-15']);
        $base = $p['base_version'];
        $row = sheetsRequireRow($s['acme'], $this->db);
        sheetsUpdateRow($s['acme'], ['cells' => ['probability' => '0.7'], 'expected_version' => $row['version']], $u['id'], $this->db);
        $live = sheetsRequireRow($s['acme'], $this->db)['version'];
        sheetsAcquireLease($s['wb'], $priya['id'], false, $this->db);
        $this->signIn($u);
        [$html] = $this->page('admin/proposals.php');
        $c = $this->card($html, $p['id']);
        $why = "Row changed since this proposal (v$base → v$live)";
        $this->assertStringContainsString('data-stale="1"', $c);
        $this->assertStringContainsString('<p class="sheet-proposal__stale" data-stale-line><span aria-hidden="true">▲</span> <span data-stale-text>' . $why . '</span></p>', $c);
        $this->assertStringContainsString('data-proposal-action="accept" aria-keyshortcuts="A" disabled title="' . $why . '. Use Edit &amp; Accept to review it against the current row.">Accept</button>', $c);
        $this->assertMatchesRegularExpression('#<a class="btn btn-outline-secondary btn-sm" data-proposal-action="edit"(?![^>]*disabled)[^>]*>Edit &amp; Accept</a>#', $c, 'Edit & Accept stays enabled');
        $this->assertStringContainsString('<p class="sheet-proposal__lease" data-lease-line>Priya is editing this workbook</p>', $c);

        // A deleted column reads in words.
        $q = $this->propose($scout, $s, $s['birch'], ['close' => '2027-01-01']);
        sheetsDeleteColumn($s['cols']['close'], ['expected_version' => $this->version($s['wb'])], $u['id'], $this->db);
        [$html] = $this->page('admin/proposals.php');
        $this->assertStringContainsString('<span data-stale-text>Column Close was deleted</span>', $this->card($html, $q['id']));

        // The server rechecks: a stale Accept is a 409 that re-renders the card in place.
        [$status, $body] = $this->act(['action' => 'accept', 'id' => (string)$p['id']]);
        $this->assertSame(409, $status);
        $this->assertSame('proposal.stale', $body['code']);
        $this->assertStringContainsString('data-proposal-id="' . $p['id'] . '"', $body['html']);
        $this->assertStringContainsString('data-stale="1"', $body['html']);
        $this->assertSame('pending', sheetsGetProposal($p['id'], $this->db)['status']);
        $this->assertSame(['probability' => '0.7'], array_intersect_key(['probability' => sheetsRequireRow($s['acme'], $this->db)['cells'][$s['cols']['probability']]], ['probability' => 1]));
    }

    public function testAcceptCollapsesAsTheHumanAndUndoRestoresThePreAcceptRevision(): void
    {
        $u = $this->user();
        $scout = $this->agent();
        $s = $this->workbook($u);
        $p = $this->propose($scout, $s, $s['acme'], ['close' => '2026-12-15', 'probability' => '0.8']);
        $this->signIn($u);
        [$status, $body] = $this->act(['action' => 'accept', 'id' => (string)$p['id']]);
        $this->assertSame(200, $status, json_encode($body));
        $this->assertTrue($body['success']);
        $this->assertSame("Accepted scout's proposal", $body['summary']);
        $row = sheetsRequireRow($s['acme'], $this->db);
        $this->assertSame('2026-12-15', $row['cells'][$s['cols']['close']]);
        $this->assertSame($u['id'], $row['updated_by_user_id'] ?? $u['id']);
        $this->assertSame('accepted', sheetsGetProposal($p['id'], $this->db)['status']);
        // A pre-accept revision exists (cut because row writes existed since the latest revision) and is older.
        $undo = (int)$body['undo_version'];
        $this->assertLessThan($body['workbook']['version'], $undo);
        $this->assertSame("Before accepting scout's proposal", sheetsGetRevision($s['wb'], $undo, false, $this->db)['change_summary']);
        $this->assertSame("Accepted scout's proposal", sheetsGetRevision($s['wb'], $body['workbook']['version'], false, $this->db)['change_summary']);
        $logs = sheetsListAuditLogs(['action' => 'proposal.accept'], $this->db);
        $this->assertNotEmpty($logs);

        [$html] = $this->page('admin/proposals.php');
        $this->assertStringNotContainsString('<article class="sheet-proposal"', $html, 'the card is gone');
        $this->assertMatchesRegularExpression('#<li class="sheet-proposal-decided" data-proposal-id="' . $p['id'] . '" data-status="accepted"><span class="sheet-proposal-decided__status">Accepted</span> <span class="sheet-proposal-decided__what">± Cells · Scout<span class="sheet-agent-chip">Agent</span>#', $html);

        // Undo restores the pre-accept revision as a new version.
        [$status, $u2] = $this->act(['action' => 'undo_accept', 'workbook_id' => (string)$s['wb'], 'version' => (string)$undo, 'expected_version' => (string)$body['workbook']['version']]);
        $this->assertSame(200, $status, json_encode($u2));
        $this->assertSame('2026-11-30', sheetsRequireRow($s['acme'], $this->db)['cells'][$s['cols']['close']]);
        $this->assertGreaterThan($body['workbook']['version'], $u2['workbook']['version']);

        // A second accept with no row writes since the latest revision cuts no extra "Before" revision.
        $q = $this->propose($scout, $s, $s['birch'], ['signed' => '1'], 'row_patch');
        $before = $this->version($s['wb']);
        [, $b2] = $this->act(['action' => 'accept', 'id' => (string)$q['id']]);
        $this->assertSame($before, $b2['undo_version']);
        $this->assertSame($before + 1, $b2['workbook']['version']);

        // Accepting something already decided is a 409 with no card.
        [$status, $b3] = $this->act(['action' => 'accept', 'id' => (string)$q['id']]);
        $this->assertSame(409, $status);
        $this->assertSame('proposal.not_pending', $b3['code']);
        $this->assertSame('', $b3['html']);
    }

    public function testRejectUndoAndTellAgentWhy(): void
    {
        $u = $this->user();
        $other = $this->user('priya', 'member');
        $scout = $this->agent();
        $s = $this->workbook($u);
        $p = $this->propose($scout, $s, $s['acme'], ['probability' => '0.9']);
        $this->signIn($u);
        [$status, $body] = $this->act(['action' => 'reject', 'id' => (string)$p['id']]);
        $this->assertSame(200, $status);
        $this->assertSame('Scout', $body['agent']);
        $this->assertSame('rejected', sheetsGetProposal($p['id'], $this->db)['status']);

        // "Tell Scout why" sets the review note on my own recent rejection.
        [$status] = $this->act(['action' => 'note', 'id' => (string)$p['id'], 'review_note' => '  The customer has not signed yet.  ']);
        $this->assertSame(200, $status);
        $this->assertSame('The customer has not signed yet.', sheetsGetProposal($p['id'], $this->db)['review_note']);
        $this->assertNotEmpty(sheetsListAuditLogs(['action' => 'proposal.review_note'], $this->db));
        [$html] = $this->page('admin/proposals.php');
        $this->assertStringContainsString('<span class="sheet-proposal-decided__note">“The customer has not signed yet.”</span>', $html);
        $this->assertStringContainsString('data-status="rejected"><span class="sheet-proposal-decided__status">Rejected</span>', $html);

        // Someone else cannot annotate or undo it.
        $this->signIn($other);
        [$status, $b] = $this->act(['action' => 'note', 'id' => (string)$p['id'], 'review_note' => 'nope']);
        $this->assertSame([409, 'proposal.not_rejected_by_you'], [$status, $b['code']]);
        [$status] = $this->act(['action' => 'undo_reject', 'id' => (string)$p['id']]);
        $this->assertSame(409, $status);

        // Undo brings the card back and clears the note.
        $this->signIn($u);
        [$status, $b] = $this->act(['action' => 'undo_reject', 'id' => (string)$p['id']]);
        $this->assertSame(200, $status);
        $this->assertStringStartsWith('<article class="sheet-proposal" tabindex="0" data-proposal-id="' . $p['id'] . '"', $b['html']);
        $fresh = sheetsGetProposal($p['id'], $this->db);
        $this->assertSame(['pending', ''], [$fresh['status'], $fresh['review_note']]);
        // No note on a pending proposal.
        [$status] = $this->act(['action' => 'note', 'id' => (string)$p['id'], 'review_note' => 'late']);
        $this->assertSame(409, $status);

        // Expired: the 15-minute window is enforced for the note too.
        $this->act(['action' => 'reject', 'id' => (string)$p['id']]);
        $this->db->prepare('UPDATE proposals SET reviewed_at = :t WHERE id = :id')->execute([':t' => '2020-01-01T00:00:00Z', ':id' => $p['id']]);
        [$status, $b] = $this->act(['action' => 'note', 'id' => (string)$p['id'], 'review_note' => 'too late']);
        $this->assertSame([409, 'proposal.undo_expired'], [$status, $b['code']]);
        [, $b] = $this->act(['action' => 'reject', 'id' => (string)$p['id']]);
        $this->assertSame('proposal.not_pending', $b['code']);
        $this->assertSame('', $b['html']);
    }

    public function testSetReviewNoteHelperGuards(): void
    {
        $u = $this->user();
        $scout = $this->agent();
        $s = $this->workbook($u);
        $p = $this->propose($scout, $s, $s['acme'], ['probability' => '0.9']);
        sheetsRejectProposal($u, $p['id'], null, $this->db);
        $this->assertSame('Why not', sheetsSetProposalReviewNote($u, $p['id'], 'Why not', $this->db)['review_note']);
        $this->assertSame('', sheetsSetProposalReviewNote($u, $p['id'], null, $this->db)['review_note']);
        try {
            sheetsSetProposalReviewNote($u, $p['id'], str_repeat('x', 2001), $this->db);
            $this->fail('too long');
        } catch (SheetsValidationException $e) {
            $this->assertSame('validation.invalid_review_note', $e->errorCode);
        }
        try {
            sheetsSetProposalReviewNote($scout, $p['id'], 'hi', $this->db);
            $this->fail('agents cannot');
        } catch (\SheetsForbiddenException $e) {
            $this->assertSame('auth.human_required', $e->errorCode);
        }
        sheetsTrashWorkbook($s['wb'], $u['id'], null, $this->db);
        $this->expectException(SheetsConflictException::class);
        sheetsSetProposalReviewNote($u, $p['id'], 'trashed', $this->db);
    }

    public function testOneProposalPerRequestCsrfAndUnknownAction(): void
    {
        $u = $this->user();
        $scout = $this->agent();
        $s = $this->workbook($u);
        $p = $this->propose($scout, $s, $s['acme'], ['probability' => '0.9']);
        $q = $this->propose($scout, $s, $s['birch'], ['probability' => '0.2']);
        $this->signIn($u);
        foreach ([['ids' => [$p['id'], $q['id']]], ['id' => [$p['id'], $q['id']]], ['proposal_ids' => (string)$p['id']]] as $bulk) {
            foreach (['accept', 'reject'] as $action) {
                [$status, $b] = $this->act(['action' => $action] + $bulk);
                $this->assertSame([400, 'proposal.bulk_not_supported'], [$status, $b['code']], json_encode($bulk));
            }
        }
        $this->assertSame(2, sheetsProposalPendingTotal(null, $this->db));
        [$status, $b] = $this->act(['action' => 'accept', 'id' => (string)$p['id'], 'csrf_token' => 'bad'], false);
        $this->assertSame([403, 'auth.csrf_invalid'], [$status, $b['code']]);
        [$status, $b] = $this->act(['action' => 'accept_all']);
        $this->assertSame([400, 'validation.unknown_action'], [$status, $b['code']]);
        [$status] = $this->act(['action' => 'accept', 'id' => '999']);
        $this->assertSame(404, $status);
        [$status, $b] = $this->act(['action' => 'accept', 'id' => (string)$p['id'], 'cells_json' => '[1,2]']);
        $this->assertSame([400, 'validation.invalid_cells'], [$status, $b['code']]);
        $this->assertSame('pending', sheetsGetProposal($p['id'], $this->db)['status']);
    }

    public function testWorkbookFilterAndDecidedSection(): void
    {
        $u = $this->user();
        $scout = $this->agent();
        $s = $this->workbook($u);
        $other = sheetsCreateWorkbookForUi($u['id'], 'Hiring plan', $this->db);
        $p = $this->propose($scout, $s, $s['acme'], ['probability' => '0.9']);
        sheetsSubmitProposal($scout, ['proposal_type' => 'cell_patch', 'workbook_id' => $other['workbook']['id'], 'table_id' => $other['table']['id'],
            'row_id' => $other['row']['id'], 'base_version' => 1, 'cells' => ['name' => 'Recruiter']], $this->db);
        $w = $this->propose($scout, $s, $s['birch'], ['probability' => '0.3']);
        sheetsWithdrawProposal($scout, $w['id'], $this->db);
        $this->signIn($u);
        [$html] = $this->page('admin/proposals.php', 'GET', ['wb' => (string)$s['wb']]);
        $this->assertStringContainsString('<p class="sheet-muted sheet-proposals-filter" data-proposals-filter="' . $s['wb'] . '">Showing proposals for “Q4 pipeline” · <a href="/admin/proposals.php">Show all</a></p>', $html);
        $this->assertStringContainsString('data-proposals-count>1 waiting</p>', $html);
        $this->assertSame(1, substr_count($html, '<article class="sheet-proposal"'));
        $this->assertSame($s['wb'], $this->contextFrom($html)['workbook_id']);
        $this->assertSame($p['id'], $this->contextFrom($html)['focused_proposal_id']);
        $this->assertStringContainsString('<summary>Decided in the last 7 days (1)</summary>', $html);
        $this->assertStringContainsString('data-status="withdrawn"><span class="sheet-proposal-decided__status">Withdrawn</span>', $html);
        [$html] = $this->page('admin/proposals.php');
        $this->assertStringContainsString('data-proposals-count>2 waiting</p>', $html);
        $this->assertStringNotContainsString('data-proposals-filter', $html);
        [$html] = $this->page('admin/proposals.php', 'GET', ['wb' => '9999']);
        $this->assertStringNotContainsString('data-proposals-filter', $html, 'unknown workbook: no filter');
    }

    // ------------------------------------------------------------ Edit & Accept (§5.12)

    public function testEditAndAcceptOpensADraftAndSaveAndAcceptAppliesTheEdits(): void
    {
        $u = $this->user();
        $scout = $this->agent();
        $s = $this->workbook($u);
        $p = $this->propose($scout, $s, $s['acme'], ['close' => '2026-12-15', 'probability' => '0.8']);
        // Stale on purpose: Edit & Accept stays available.
        $row = sheetsRequireRow($s['acme'], $this->db);
        $row = sheetsUpdateRow($s['acme'], ['cells' => ['name' => 'Acme renewal 2027'], 'expected_version' => $row['version']], $u['id'], $this->db);
        $this->signIn($u);
        [$html] = $this->page('admin/workbook.php', 'GET', ['id' => (string)$s['wb'], 'proposal' => (string)$p['id']]);
        $this->assertSame(1, preg_match('#<script type="application/json" id="sheet-grid-data">(.*?)</script>#s', $html, $m));
        $data = json_decode($m[1], true);
        $review = $data['review'];
        $this->assertSame($p['id'], $review['id']);
        $this->assertSame(['Scout', 'cells', '± Cells', $s['table'], $s['acme']], [$review['agent'], $review['kind'], $review['label'], $review['table_id'], $review['row_id']]);
        $this->assertSame([(string)$s['cols']['close'] => '2026-12-15', (string)$s['cols']['probability'] => '0.8'], $review['cells']);
        $this->assertSame($row['version'], $review['row']['version']);
        $this->assertSame('/admin/proposals.php?wb=' . $s['wb'], $review['back']);
        $this->assertStringStartsWith('Row changed since this proposal', $review['stale'][0]);
        $this->assertSame(['row_id' => $s['acme'], 'column_id' => null], $data['jump']);
        $ctx = $this->contextFrom($html);
        $this->assertSame([$p['id'], $s['acme']], [$ctx['focused_proposal_id'], $ctx['row_id']]);
        // The drawer still has exactly three tabs; the third is off.
        $this->assertSame(3, substr_count($html, 'class="sheet-drawer__tab" role="tab"'));
        $this->assertStringContainsString('aria-disabled="true">Companion is off</button>', $html);

        // Save & Accept: the human's edited cells with the live row version.
        [$status, $body] = $this->act(['action' => 'accept', 'id' => (string)$p['id'],
            'cells_json' => json_encode([(string)$s['cols']['close'] => '2026-12-20']), 'expected_version' => (string)$row['version']]);
        $this->assertSame(200, $status, json_encode($body));
        $live = sheetsRequireRow($s['acme'], $this->db);
        $this->assertSame(['2026-12-20', '0.6'], [$live['cells'][$s['cols']['close']], $live['cells'][$s['cols']['probability']]]);
        $this->assertSame('accepted', sheetsGetProposal($p['id'], $this->db)['status']);
        $log = sheetsListAuditLogs(['action' => 'proposal.accept'], $this->db)[0];
        $this->assertTrue(($log['details']['edited'] ?? $log['details_json']['edited'] ?? null) ?? str_contains(json_encode($log), '"edited":true'));

        // A decided / foreign proposal opens no draft and says so.
        [$html] = $this->page('admin/workbook.php', 'GET', ['id' => (string)$s['wb'], 'proposal' => (string)$p['id']]);
        $this->assertStringContainsString('That proposal is no longer waiting for review.', $html);
        $this->assertSame(1, preg_match('#<script type="application/json" id="sheet-grid-data">(.*?)</script>#s', $html, $m));
        $this->assertNull(json_decode($m[1], true)['review']);
    }

    public function testEditAndAcceptOnANewRowAndAStaleRowVersion(): void
    {
        $u = $this->user();
        $scout = $this->agent();
        $s = $this->workbook($u);
        $new = $this->propose($scout, $s, null, ['name' => 'Cobalt', 'probability' => '0.5'], 'row_patch');
        $this->signIn($u);
        [$html] = $this->page('admin/workbook.php', 'GET', ['id' => (string)$s['wb'], 'proposal' => (string)$new['id']]);
        preg_match('#<script type="application/json" id="sheet-grid-data">(.*?)</script>#s', $html, $m);
        $review = json_decode($m[1], true)['review'];
        $this->assertSame(['new_row', '＋ Row', null, null], [$review['kind'], $review['label'], $review['row_id'], $review['row']]);
        [$status, $body] = $this->act(['action' => 'accept', 'id' => (string)$new['id'], 'cells_json' => json_encode([(string)$s['cols']['name'] => 'Cobalt Ltd', (string)$s['cols']['probability'] => '0.5'])]);
        $this->assertSame(200, $status, json_encode($body));
        $this->assertSame('Cobalt Ltd', sheetsRequireRow($body['row']['id'], $this->db)['cells'][$s['cols']['name']]);

        // Edit & Accept against a row that moved since the card was opened: 409 row.version_conflict, still pending.
        $p = $this->propose($scout, $s, $s['birch'], ['probability' => '0.4']);
        $v = sheetsRequireRow($s['birch'], $this->db)['version'];
        sheetsUpdateRow($s['birch'], ['cells' => ['name' => 'Birch & Co'], 'expected_version' => $v], $u['id'], $this->db);
        [$status, $body] = $this->act(['action' => 'accept', 'id' => (string)$p['id'], 'cells_json' => json_encode([(string)$s['cols']['probability'] => '0.45']), 'expected_version' => (string)$v]);
        $this->assertSame(409, $status);
        $this->assertSame('row.version_conflict', $body['code']);
        $this->assertSame('pending', sheetsGetProposal($p['id'], $this->db)['status']);
        $this->assertStringContainsString('data-stale="1"', $body['html']);
    }

    // ------------------------------------------------------------ Agents (§11)

    public function testAgentsPageLabelsSentencesConfirmCopyAndSave(): void
    {
        $u = $this->user();
        $scout = $this->agent('scout');
        $atlas = $this->agent('atlas');
        $s = $this->workbook($u);
        sheetsSetAgentPolicy($atlas['id'], $s['wb'], 'read_only', $this->db);
        sheetsSetAgentPolicy($atlas['id'], null, 'propose', $this->db, true, 50);
        $key = sheetsCreateApiKey($scout['id'], 'scout key', [], 'standard', $this->db);
        $this->db->prepare('UPDATE api_keys SET last_used_at = :t WHERE user_id = :u')->execute([':t' => gmdate('Y-m-d\TH:i:s\Z', time() - 7200), ':u' => $scout['id']]);
        $this->assertNotEmpty($key);
        $this->signIn($u);
        [$html] = $this->page('admin/agents.php');
        $this->assertSame('agents', $this->contextFrom($html)['page']);
        $this->assertStringContainsString('data-full-confirm="This agent will change your tables without asking. A version is saved before its first change, so you can restore."', $html);
        $this->assertSame(2, substr_count($html, '<article class="sheet-agent"'));
        foreach (['Read-only' => 'Can read every workbook, change nothing.', 'Propose' => 'Can propose cell and row changes; nothing ships without a human yes.', 'Full control' => 'Can create, edit and save directly.'] as $label => $sentence) {
            $this->assertSame(2, substr_count($html, '<span class="sheet-policy__name">' . $label . '</span><span class="sheet-policy__opt-sentence">' . $sentence . '</span>'), $label);
            $this->assertSame(2, substr_count($html, 'data-sentence="' . $sentence . '"'));
        }
        $this->assertSame(3 * 2, substr_count($html, 'type="radio" class="btn-check sheet-policy__radio" name="level"'));
        $this->assertSame(2, substr_count($html, '<button type="submit" class="btn btn-primary btn-sm" data-save-policy>Save policy</button>'));
        $this->assertStringContainsString('<p class="sheet-policy__sentence" data-policy-sentence aria-live="polite">Can propose cell and row changes; nothing ships without a human yes.</p>', $html);
        $this->assertStringContainsString('value="propose" checked', $html, 'new agents default to Propose');
        $this->assertStringContainsString('<summary>Scope <span aria-hidden="true">▾</span></summary>', $html);
        $this->assertStringContainsString('name="max_proposals_per_hour" min="1" max="1000" step="1" inputmode="numeric" required value="20"', $html);
        $this->assertStringContainsString('required value="50"', $html);
        $this->assertStringContainsString('<label class="form-check-label" for="agent-share-' . $scout['id'] . '">May create share links</label>', $html);
        $this->assertStringContainsString('<p class="sheet-muted small sheet-agent__overrides" data-overrides="1">+1 workbook override</p>', $html);
        $this->assertMatchesRegularExpression('#data-last-activity>Last active <time[^>]*>2 h ago</time>#', $html);
        $this->assertStringContainsString('data-last-activity>No activity yet</span>', $html);
        $this->assertStringContainsString('<label class="form-check-label" for="agent-active-' . $scout['id'] . '">Active</label>', $html);
        $this->assertStringContainsString('<script src="/assets/js/agents.js?v=1"></script>', $html);

        // Save policy: audit-logged; Max proposals per hour and share links.
        $base = ['csrf_token' => sheetsCsrfToken(), 'action' => 'save_policy', 'agent_user_id' => (string)$scout['id'], 'active' => '1'];
        [, $r] = $this->page('admin/agents.php', 'POST', [], $base + ['level' => 'read_only', 'max_proposals_per_hour' => '30', 'allow_public_share' => '1']);
        $this->assertSame('/admin/agents.php', $r->location);
        $this->assertSame(['Saved Scout’s policy: Read-only.'], $this->flashes());
        $pol = sheetsGetPolicyRow($scout['id'], null, $this->db);
        $this->assertSame(['read_only', 30, true], [$pol['level'], $pol['max_proposals_per_hour'], $pol['allow_public_share']]);
        $this->assertCount(1, sheetsListAuditLogs(['action' => 'agent_policy.set'], $this->db));

        // Full control the first time needs the confirm; Cancel = nothing saved.
        $this->signIn($u);
        $this->page('admin/agents.php', 'POST', [], $base + ['level' => 'full_manage', 'max_proposals_per_hour' => '30']);
        $this->assertSame(['Confirm Full control before saving: ' . SHEETS_FULL_CONTROL_CONFIRM], $this->flashes());
        $this->assertSame('read_only', sheetsGetPolicyRow($scout['id'], null, $this->db)['level']);
        $this->signIn($u);
        $this->page('admin/agents.php', 'POST', [], $base + ['level' => 'full_manage', 'max_proposals_per_hour' => '30', 'confirm_full' => '1']);
        $this->assertSame('full_manage', sheetsGetPolicyRow($scout['id'], null, $this->db)['level']);
        $this->assertTrue(sheetsAgentEverFullControl($scout['id'], $this->db));
        // Not the first time any more: no confirm needed (even after going back down).
        $this->signIn($u);
        $this->page('admin/agents.php', 'POST', [], $base + ['level' => 'propose', 'max_proposals_per_hour' => '30']);
        $this->page('admin/agents.php', 'POST', [], $base + ['level' => 'full_manage', 'max_proposals_per_hour' => '30']);
        $this->assertSame('full_manage', sheetsGetPolicyRow($scout['id'], null, $this->db)['level']);
        [$html] = $this->page('admin/agents.php');
        $this->assertStringContainsString('data-agent-id="' . $scout['id'] . '" data-level="full_manage" data-ever-full="1"', $html);

        // Active switch off → users.status disabled (the row stays listed); back on → active.
        $this->signIn($u);
        $off = $base;
        unset($off['active']);
        $this->page('admin/agents.php', 'POST', [], $off + ['level' => 'propose', 'max_proposals_per_hour' => '20']);
        $this->assertSame('disabled', sheetsGetUserById($scout['id'], $this->db)['status']);
        [$html] = $this->page('admin/agents.php');
        $this->assertSame(2, substr_count($html, '<article class="sheet-agent"'));
        $this->assertMatchesRegularExpression('#id="agent-active-' . $scout['id'] . '"><label#', $html, 'switch unchecked');
        $this->page('admin/agents.php', 'POST', [], $base + ['level' => 'propose', 'max_proposals_per_hour' => '20']);
        $this->assertSame('active', sheetsGetUserById($scout['id'], $this->db)['status']);
    }

    public function testAgentsPostRefusals(): void
    {
        $u = $this->user();
        $member = $this->user('priya', 'member');
        $scout = $this->agent();
        $base = ['action' => 'save_policy', 'agent_user_id' => (string)$scout['id'], 'level' => 'read_only', 'max_proposals_per_hour' => '20', 'active' => '1'];
        $cases = [
            [$u, ['csrf_token' => 'bad'] + $base, 'Your session expired. Please try again.'],
            [$member, $base, 'Only admins can change agent policies.'],
            [$u, ['action' => 'nope'] + $base, 'Unknown action.'],
            [$u, ['agent_user_id' => (string)$u['id']] + $base, 'That agent does not exist.'],
            [$u, ['max_proposals_per_hour' => 'lots'] + $base, 'Max proposals per hour must be a whole number from 1 to 1,000.'],
            [$u, ['max_proposals_per_hour' => '1001'] + $base, 'max_proposals_per_hour must be an integer from 1 to 1000.'],
            [$u, ['max_proposals_per_hour' => '0'] + $base, 'max_proposals_per_hour must be an integer from 1 to 1000.'],
            [$u, ['level' => 'god_mode'] + $base, 'level must be one of: read_only, propose, full_manage.'],
        ];
        foreach ($cases as [$who, $post, $msg]) {
            $this->signIn($who);
            $post += ['csrf_token' => sheetsCsrfToken()];
            [, $r] = $this->page('admin/agents.php', 'POST', [], $post);
            $this->assertSame('/admin/agents.php', $r->location);
            $this->assertSame([$msg], $this->flashes(), $msg);
        }
        $pol = sheetsGetPolicyRow($scout['id'], null, $this->db);
        $this->assertSame(['propose', 20], [$pol['level'], $pol['max_proposals_per_hour']], 'nothing saved (the default policy row is untouched)');
        $this->assertCount(0, sheetsListAuditLogs(['action' => 'agent_policy.set'], $this->db));
        $this->signIn($member);
        [$html] = $this->page('admin/agents.php');
        $this->assertStringContainsString('Only admins can change policies.', $html);
        $this->assertStringNotContainsString('data-save-policy', $html);
        $this->assertStringContainsString('<fieldset class="sheet-policy" disabled>', $html);
    }

    public function testAgentsEmptyState(): void
    {
        $this->signIn($this->user());
        [$html] = $this->page('admin/agents.php');
        $this->assertStringContainsString('<p class="sheet-empty" data-empty="agents">No agent accounts yet. New agents start at Propose.</p>', $html);
    }
}
