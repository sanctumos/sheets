<?php
declare(strict_types=1);

namespace SanctumSheets\Tests\Unit;

use PDO;
use SanctumSheets\Tests\TestCase;

final class ProposalsTest extends TestCase
{
    private PDO $db;
    private array $alice;
    private array $bob;
    private array $bot;
    private array $bot2;
    private int $wb;
    private int $tid;
    /** @var array<string,array> slug => column */
    private array $cols = [];

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['__sheets_test_mode'] = true;
        $_GET = [];
        require_once __DIR__ . '/../../../public/includes/proposals.php';
        $this->db = $this->memDb();
        $GLOBALS['__sheets_db'] = $this->db;
        $this->alice = sheetsCreateUser(['username' => 'alice', 'email' => 'alice@example.com', 'password' => 'password-123', 'role' => 'admin'], $this->db);
        $this->bob = sheetsCreateUser(['username' => 'bob', 'email' => 'bob@example.com', 'password' => 'password-123'], $this->db);
        $this->bot = sheetsCreateUser(['username' => 'scout', 'email' => 'scout@example.com', 'account_type' => 'agent'], $this->db);
        $this->bot2 = sheetsCreateUser(['username' => 'ranger', 'email' => 'ranger@example.com', 'account_type' => 'agent'], $this->db);
        $this->wb = sheetsCreateWorkbook(['title' => 'Pipeline'], $this->alice['id'], $this->db)['id'];
        $this->tid = sheetsCreateTable($this->wb, ['name' => 'Deals', 'expected_version' => 1], $this->alice['id'], $this->db)['table']['id'];
        $v = 2;
        foreach ([
            ['name' => 'Name'],
            ['name' => 'Amount', 'col_type' => 'number'],
            ['name' => 'Stage', 'col_type' => 'single_select', 'options' => [['label' => 'Lead', 'slot' => 1], ['label' => 'Won', 'slot' => 4]]],
            ['name' => 'Double', 'col_type' => 'number', 'formula' => '= [Amount] * 2'],
        ] as $def) {
            $out = sheetsCreateColumn($this->tid, $def + ['expected_version' => $v], $this->alice['id'], $this->db);
            $v = $out['workbook']['version'];
            $this->cols[$out['column']['slug']] = $out['column'];
        }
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
        $this->fail('expected domain exception');
    }

    private function ex(callable $fn): \SheetsDomainException
    {
        try {
            $fn();
        } catch (\SheetsDomainException $e) {
            return $e;
        }
        $this->fail('expected domain exception');
    }

    private function row(array $cells = []): array
    {
        return sheetsCreateRow($this->tid, ['cells' => $cells], $this->alice['id'], $this->db);
    }

    private function wbVersion(): int
    {
        return sheetsRequireWorkbook($this->wb, true, $this->db)['version'];
    }

    private function propose(array $actor, array $row, array $cells, string $type = 'cell_patch', array $extra = []): array
    {
        return sheetsSubmitProposal($actor, [
            'proposal_type' => $type, 'workbook_id' => $this->wb, 'table_id' => $this->tid,
            'row_id' => $row['id'], 'base_version' => $row['version'], 'cells' => $cells,
        ] + $extra, $this->db);
    }

    private function sqlCount(string $sql): int
    {
        return (int)$this->db->query($sql)->fetchColumn();
    }

    public function testProposeAgentSubmitsCellPatchAndEventIsEmitted(): void
    {
        $r = $this->row(['name' => 'Acme', 'amount' => '10']);
        $p = $this->propose($this->bot, $r, ['amount' => '25', 'stage' => 'Won'], 'cell_patch', ['rationale' => '  per email  ']);
        $this->assertSame('pending', $p['status']);
        $this->assertSame('cell_patch', $p['proposal_type']);
        $this->assertSame('cells', $p['kind']);
        $this->assertSame($r['id'], $p['row_id']);
        $this->assertSame(1, $p['base_version']);
        $this->assertSame(1, $p['live_version']);
        $this->assertFalse($p['stale']);
        $amount = $this->cols['amount']['id'];
        $stage = $this->cols['stage']['id'];
        $this->assertSame([$amount => '25', $stage => 'Won'], $p['cells']);
        $this->assertSame([$amount => '10', $stage => ''], $p['current_cells']);
        $this->assertSame('number', $p['columns'][$amount]['col_type']);
        $this->assertSame('per email', $p['rationale']);
        $this->assertSame(['id' => $this->bot['id'], 'username' => 'scout', 'account_type' => 'agent'], $p['author']);
        $this->assertSame('Pipeline', $p['workbook_title']);
        $this->assertSame('Deals', $p['table_name']);
        $this->assertFalse($p['workbook_trashed']);
        $this->assertNull($p['reviewed_by_user_id']);

        // patch_json keeps column ids (no A1), and the row itself is untouched.
        $json = (string)$this->db->query('SELECT patch_json FROM proposals')->fetchColumn();
        $this->assertStringContainsString('"' . $amount . '":"25"', $json);
        $this->assertSame('10', sheetsRequireRow($r['id'], $this->db)['cells'][$amount]);

        $ev = sheetsListOutboxEvents(['event_type' => 'proposal.submitted'], $this->db);
        $this->assertCount(1, $ev);
        $this->assertSame($p['id'], $ev[0]['payload']['proposal_id']);
        $this->assertSame($r['id'], $ev[0]['payload']['row_id']);
        $this->assertSame(['id' => $this->bot['id'], 'username' => 'scout'], $ev[0]['payload']['actor']);
        $this->assertArrayNotHasKey('cells', $ev[0]['payload']);
    }

    public function testFullManageAgentAndHumanMayAlsoPropose(): void
    {
        sheetsSetAgentPolicy($this->bot['id'], $this->wb, 'full_manage', $this->db);
        $r = $this->row();
        $this->assertSame('pending', $this->propose($this->bot, $r, ['name' => 'x'])['status']);
        $this->assertSame('pending', $this->propose($this->bob, $r, ['name' => 'y'])['status']);
    }

    public function testReadOnlyAgentCannotPropose(): void
    {
        sheetsSetAgentPolicy($this->bot['id'], null, 'read_only', $this->db);
        $r = $this->row();
        $this->assertSame('policy.proposal_denied', $this->code(fn () => $this->propose($this->bot, $r, ['name' => 'x'])));
        $this->assertSame(0, $this->sqlCount('SELECT COUNT(*) FROM proposals'));
        // A workbook override beats the global row.
        sheetsSetAgentPolicy($this->bot['id'], $this->wb, 'propose', $this->db);
        $this->assertSame('pending', $this->propose($this->bot, $r, ['name' => 'x'])['status']);
    }

    public function testFormulaTargetIs422AndNothingInserted(): void
    {
        $r = $this->row();
        $e = $this->ex(fn () => $this->propose($this->bot, $r, ['amount' => '1', 'double' => '9']));
        $this->assertSame('formula.read_only', $e->errorCode);
        $this->assertSame(422, $e->status);
        $this->assertSame(0, $this->sqlCount('SELECT COUNT(*) FROM proposals'));
        $this->assertSame(0, $this->sqlCount("SELECT COUNT(*) FROM outbox_events WHERE event_type LIKE 'proposal.%'"));
    }

    public function testSubmitValidation(): void
    {
        $r = $this->row();
        $base = ['proposal_type' => 'cell_patch', 'workbook_id' => $this->wb, 'table_id' => $this->tid, 'row_id' => $r['id'], 'base_version' => 1, 'cells' => ['name' => 'x']];
        $sub = fn (array $in, ?array $actor = null) => sheetsSubmitProposal($actor ?? $this->bot, $in, $this->db);
        $this->assertSame('validation.invalid_proposal_type', $this->code(fn () => $sub(['proposal_type' => 'patch'] + $base)));
        $this->assertSame('validation.invalid_proposal_type', $this->code(fn () => $sub(['proposal_type' => 'comment'] + $base)));
        $this->assertSame('validation.missing_workbook_id', $this->code(fn () => $sub(['workbook_id' => null] + $base)));
        $this->assertSame('validation.missing_table_id', $this->code(fn () => $sub(['table_id' => 'x'] + $base)));
        $this->assertSame('validation.missing_row_id', $this->code(fn () => $sub(['row_id' => null] + $base)));
        $this->assertSame('validation.invalid_row_id', $this->code(fn () => $sub(['row_id' => 'abc'] + $base)));
        $this->assertSame('validation.invalid_cells', $this->code(fn () => $sub(['cells' => []] + $base)));
        $this->assertSame('validation.invalid_cells', $this->code(fn () => $sub(['cells' => 'x'] + $base)));
        $this->assertSame('validation.invalid_rationale', $this->code(fn () => $sub(['rationale' => str_repeat('a', 2001)] + $base)));
        $this->assertSame('validation.invalid_rationale', $this->code(fn () => $sub(['rationale' => ['x']] + $base)));
        $this->assertSame('validation.missing_base_version', $this->code(fn () => $sub(['base_version' => null] + $base)));
        $this->assertSame('validation.missing_base_version', $this->code(fn () => $sub(['base_version' => -1] + $base)));
        $this->assertSame('workbook.not_found', $this->code(fn () => $sub(['workbook_id' => 999] + $base)));
        $this->assertSame('table.not_found', $this->code(fn () => $sub(['table_id' => 999] + $base)));
        $this->assertSame('row.not_found', $this->code(fn () => $sub(['row_id' => 999] + $base)));
        $this->assertSame('validation.unknown_column', $this->code(fn () => $sub(['cells' => ['nope' => 1]] + $base)));
        $this->assertSame('validation.unknown_column', $this->code(fn () => $sub(['cells' => [9999 => 1]] + $base)));
        $this->assertSame('validation.invalid_cell', $this->code(fn () => $sub(['cells' => ['stage' => 'Lost']] + $base)));
        $this->assertSame('validation.invalid_cell', $this->code(fn () => $sub(['cells' => ['amount' => 'lots']] + $base)));
        // Table in another workbook / row in another table.
        $wb2 = sheetsCreateWorkbook(['title' => 'Other'], $this->alice['id'], $this->db)['id'];
        $t2 = sheetsCreateTable($wb2, ['name' => 'T', 'expected_version' => 1], $this->alice['id'], $this->db)['table']['id'];
        sheetsCreateColumn($t2, ['name' => 'Name', 'expected_version' => 2], $this->alice['id'], $this->db);
        $r2 = sheetsCreateRow($t2, [], $this->alice['id'], $this->db);
        $this->assertSame('table.not_found', $this->code(fn () => $sub(['table_id' => $t2] + $base)));
        $this->assertSame('row.not_found', $this->code(fn () => $sub(['row_id' => $r2['id']] + $base)));
        // Bulk shapes.
        $this->assertSame('proposal.bulk_not_supported', $this->code(fn () => $sub([$base, $base])));
        $this->assertSame('proposal.bulk_not_supported', $this->code(fn () => $sub(['proposals' => [$base]])));
        // Trashed workbook.
        sheetsTrashWorkbook($this->wb, $this->alice['id'], null, $this->db);
        $this->assertSame('workbook.trashed', $this->code(fn () => $sub($base)));
        $this->assertSame(0, $this->sqlCount('SELECT COUNT(*) FROM proposals'));
        // String ids / base_version are accepted.
        sheetsRestoreWorkbook($this->wb, $this->alice['id'], $this->db);
        $p = $sub(['row_id' => (string)$r['id'], 'base_version' => '1', 'rationale' => null] + $base);
        $this->assertSame('', $p['rationale']);
    }

    public function testStaleBaseVersionOnCreateIs409WithLiveRow(): void
    {
        $r = $this->row(['name' => 'Acme']);
        sheetsUpdateRow($r['id'], ['expected_version' => 1, 'cells' => ['name' => 'Acme Co']], $this->alice['id'], $this->db);
        $e = $this->ex(fn () => $this->propose($this->bot, $r, ['name' => 'x']));
        $this->assertSame('proposal.stale', $e->errorCode);
        $this->assertSame(2, $e->extra['current_version']);
        $this->assertSame('Acme Co', $e->extra['row']['cells'][$this->cols['name']['id']]);
        $this->assertSame(0, $this->sqlCount('SELECT COUNT(*) FROM proposals'));
    }

    public function testHourlyCapUsesResolvedPolicyAndIgnoresHumans(): void
    {
        $r = $this->row();
        sheetsSetAgentPolicy($this->bot['id'], null, 'propose', $this->db, null, 1);
        $this->propose($this->bot, $r, ['name' => 'a']);
        $e = $this->ex(fn () => $this->propose($this->bot, $r, ['name' => 'b']));
        $this->assertInstanceOf(\SheetsRateLimitedException::class, $e);
        $this->assertSame('proposal.rate_limited', $e->errorCode);
        $this->assertSame(1, $e->details['max_proposals_per_hour']);
        // Withdrawn ones still count (all statuses).
        $this->assertSame(1, $this->sqlCount('SELECT COUNT(*) FROM proposals'));
        // Workbook override beats global.
        sheetsSetAgentPolicy($this->bot['id'], $this->wb, 'propose', $this->db, null, 2);
        $this->propose($this->bot, $r, ['name' => 'c']);
        $this->assertSame('proposal.rate_limited', $this->code(fn () => $this->propose($this->bot, $r, ['name' => 'd'])));
        // Proposals older than an hour do not count.
        $this->db->exec("UPDATE proposals SET created_at = '2000-01-01T00:00:00Z'");
        $this->propose($this->bot, $r, ['name' => 'e']);
        // Humans are not hourly-capped; other agents have their own budget (default 20).
        for ($i = 0; $i < 3; $i++) {
            $this->propose($this->bob, $r, ['name' => "h$i"]);
        }
        $this->assertSame(20, sheetsResolveAgentMaxProposalsPerHour($this->bot2['id'], $this->wb, $this->db));
        $this->propose($this->bot2, $r, ['name' => 'z']);
    }

    public function testDefaultCapIsTwenty(): void
    {
        $r = $this->row();
        for ($i = 0; $i < 20; $i++) {
            $this->propose($this->bot, $r, ['name' => "n$i"]);
        }
        $this->assertSame('proposal.rate_limited', $this->code(fn () => $this->propose($this->bot, $r, ['name' => 'over'])));
    }

    public function testAcceptAppliesCellsRecomputesAndCutsRevision(): void
    {
        $r = $this->row(['name' => 'Acme', 'amount' => '10']);
        $p = $this->propose($this->bot, $r, ['amount' => '21']);
        $v0 = $this->wbVersion();
        // A lease held by someone else never blocks accept.
        sheetsAcquireLease($this->wb, $this->bob['id'], false, $this->db);
        $out = sheetsAcceptProposal($this->alice, $p['id'], null, $this->db);
        $this->assertSame('accepted', $out['proposal']['status']);
        $this->assertSame($this->alice['id'], $out['proposal']['reviewed_by_user_id']);
        $this->assertSame('alice', $out['proposal']['reviewer_username']);
        $this->assertNotNull($out['proposal']['reviewed_at']);
        $this->assertFalse($out['proposal']['stale'], 'decided proposals are never stale');
        $this->assertSame(2, $out['row']['version']);
        $this->assertSame('21', $out['row']['cells'][$this->cols['amount']['id']]);
        $this->assertSame('42', $out['row']['cells'][$this->cols['double']['id']], 'formula recomputed');
        $this->assertSame($v0 + 1, $out['workbook']['version']);
        $this->assertSame($v0 + 1, $out['revision']['version']);
        $this->assertStringContainsString('Accepted', $out['revision']['change_summary']);
        $this->assertSame("Accepted scout's proposal", $out['revision']['change_summary']);
        $this->assertSame($this->alice['id'], $out['revision']['created_by']);
        $snap = sheetsRequireRevision($this->wb, $v0 + 1, $this->db)['snapshot'];
        $this->assertSame('21', $snap['tables'][0]['rows'][0]['cells'][$this->cols['amount']['id']]);
        $this->assertSame($this->alice['id'], sheetsRequireWorkbook($this->wb, false, $this->db)['updated_by_user_id']);
        // FTS synced with the new value.
        $this->assertSame(1, $this->sqlCount("SELECT COUNT(*) FROM sheets_fts WHERE sheets_fts MATCH '21' AND row_id = " . $r['id']));

        $ev = sheetsListOutboxEvents(['event_type' => 'proposal.accepted'], $this->db);
        $this->assertCount(1, $ev);
        $this->assertSame($v0 + 1, $ev[0]['payload']['workbook_version']);
        $this->assertSame(2, $ev[0]['payload']['row_version']);
        $this->assertFalse($ev[0]['payload']['edited']);
        $this->assertSame('alice', $ev[0]['payload']['actor']['username']);

        $this->assertSame('proposal.not_pending', $this->code(fn () => sheetsAcceptProposal($this->alice, $p['id'], null, $this->db)));
        $this->assertSame('proposal.not_found', $this->code(fn () => sheetsAcceptProposal($this->alice, 9999, null, $this->db)));
    }

    public function testAcceptOfStaleRowIs409AndCellsUnchanged(): void
    {
        $r = $this->row(['name' => 'Acme', 'amount' => '10']);
        $p = $this->propose($this->bot, $r, ['amount' => '99']);
        sheetsUpdateRow($r['id'], ['expected_version' => 1, 'cells' => ['name' => 'Acme Co']], $this->bob['id'], $this->db);
        $listed = sheetsGetProposal($p['id'], $this->db);
        $this->assertTrue($listed['stale']);
        $this->assertSame([['code' => 'row_changed', 'base_version' => 1, 'live_version' => 2]], $listed['stale_reasons']);
        $v0 = $this->wbVersion();
        $e = $this->ex(fn () => sheetsAcceptProposal($this->alice, $p['id'], null, $this->db));
        $this->assertSame('proposal.stale', $e->errorCode);
        $this->assertSame(2, $e->extra['current_version']);
        $this->assertSame(2, $e->extra['row']['version']);
        $live = sheetsRequireRow($r['id'], $this->db);
        $this->assertSame('10', $live['cells'][$this->cols['amount']['id']]);
        $this->assertSame(2, $live['version']);
        $this->assertSame($v0, $this->wbVersion());
        $this->assertSame('pending', sheetsGetProposal($p['id'], $this->db)['status']);
    }

    public function testEditAndAcceptAppliesHumanCellsUnderRowLock(): void
    {
        $r = $this->row(['name' => 'Acme', 'amount' => '10']);
        $p = $this->propose($this->bot, $r, ['amount' => '99']);
        sheetsUpdateRow($r['id'], ['expected_version' => 1, 'cells' => ['name' => 'Acme Co']], $this->bob['id'], $this->db);
        // Missing / wrong expected_version.
        $this->assertSame('validation.missing_expected_version', $this->code(fn () => sheetsAcceptProposal($this->alice, $p['id'], ['cells' => ['amount' => '50']], $this->db)));
        $this->assertSame('row.version_conflict', $this->code(fn () => sheetsAcceptProposal($this->alice, $p['id'], ['cells' => ['amount' => '50'], 'expected_version' => 1], $this->db)));
        $this->assertSame('validation.invalid_cells', $this->code(fn () => sheetsAcceptProposal($this->alice, $p['id'], ['cells' => [], 'expected_version' => 2], $this->db)));
        $this->assertSame('formula.read_only', $this->code(fn () => sheetsAcceptProposal($this->alice, $p['id'], ['cells' => ['double' => '1'], 'expected_version' => 2], $this->db)));
        $this->assertSame('pending', sheetsGetProposal($p['id'], $this->db)['status']);
        $out = sheetsAcceptProposal($this->alice, $p['id'], ['cells' => ['amount' => '50'], 'expected_version' => 2], $this->db);
        $this->assertSame('50', $out['row']['cells'][$this->cols['amount']['id']]);
        $this->assertSame('100', $out['row']['cells'][$this->cols['double']['id']]);
        $this->assertSame('Acme Co', $out['row']['cells'][$this->cols['name']['id']]);
        $this->assertSame(3, $out['row']['version']);
        $this->assertSame('accepted', $out['proposal']['status']);
        $this->assertTrue(sheetsListOutboxEvents(['event_type' => 'proposal.accepted'], $this->db)[0]['payload']['edited']);
    }

    public function testNewRowProposalAcceptCreatesRow(): void
    {
        $p = sheetsSubmitProposal($this->bot, [
            'proposal_type' => 'row_patch', 'wb' => $this->wb, 'table_id' => $this->tid, 'base_version' => 7,
            'patch' => ['name' => 'Globex', 'amount' => '3'],
        ], $this->db);
        $this->assertNull($p['row_id']);
        $this->assertSame('new_row', $p['kind']);
        $this->assertSame(0, $p['base_version']);
        $this->assertNull($p['live_version']);
        $this->assertNull($p['current_cells']);
        $this->assertFalse($p['stale']);
        $this->assertSame('formula.read_only', $this->code(fn () => sheetsSubmitProposal($this->bot, [
            'proposal_type' => 'row_patch', 'workbook_id' => $this->wb, 'table_id' => $this->tid, 'cells' => ['double' => '1'],
        ], $this->db)));
        $before = $this->sqlCount('SELECT COUNT(*) FROM sheet_rows');
        $v0 = $this->wbVersion();
        $out = sheetsAcceptProposal($this->alice, $p['id'], null, $this->db);
        $this->assertSame($before + 1, $this->sqlCount('SELECT COUNT(*) FROM sheet_rows'));
        $this->assertSame('Globex', $out['row']['cells'][$this->cols['name']['id']]);
        $this->assertSame('6', $out['row']['cells'][$this->cols['double']['id']]);
        $this->assertSame($out['row']['id'], $out['proposal']['applied_row_id']);
        $this->assertNull($out['proposal']['row_id'], 'stays a ＋ Row card');
        $this->assertSame($v0 + 1, $out['revision']['version']);

        // Edit & Accept of a new row needs no expected_version.
        $p2 = sheetsSubmitProposal($this->bot, ['proposal_type' => 'row_patch', 'workbook_id' => $this->wb, 'table_id' => $this->tid, 'cells' => ['name' => 'X']], $this->db);
        $out2 = sheetsAcceptProposal($this->alice, $p2['id'], ['cells' => ['name' => 'Y']], $this->db);
        $this->assertSame('Y', $out2['row']['cells'][$this->cols['name']['id']]);
    }

    public function testRowPatchOnExistingRow(): void
    {
        $r = $this->row();
        $p = $this->propose($this->bot, $r, ['name' => 'N', 'amount' => '1'], 'row_patch');
        $this->assertSame('row', $p['kind']);
        $this->assertSame('1', sheetsAcceptProposal($this->alice, $p['id'], null, $this->db)['row']['cells'][$this->cols['amount']['id']]);
    }

    public function testColumnChangesMakeProposalsStale(): void
    {
        $r = $this->row();
        $pDel = $this->propose($this->bot, $r, ['name' => 'x']);
        $pType = $this->propose($this->bot, $r, ['amount' => '5']);
        $pNew = sheetsSubmitProposal($this->bot, ['proposal_type' => 'row_patch', 'workbook_id' => $this->wb, 'table_id' => $this->tid, 'cells' => ['stage' => 'Won']], $this->db);
        $pOk = sheetsSubmitProposal($this->bot, ['proposal_type' => 'row_patch', 'workbook_id' => $this->wb, 'table_id' => $this->tid, 'cells' => ['amount' => '1']], $this->db);
        $pFormula = sheetsSubmitProposal($this->bot2, ['proposal_type' => 'row_patch', 'workbook_id' => $this->wb, 'table_id' => $this->tid, 'cells' => ['amount' => '2']], $this->db);

        $v = $this->wbVersion();
        $v = sheetsDeleteColumn($this->cols['name']['id'], ['expected_version' => $v], $this->alice['id'], $this->db)['workbook']['version'];
        $v = sheetsUpdateColumn($this->cols['stage']['id'], ['col_type' => 'text', 'expected_version' => $v], $this->alice['id'], $this->db)['workbook']['version'];

        $del = sheetsGetProposal($pDel['id'], $this->db);
        $this->assertTrue($del['stale']);
        $this->assertSame('column_deleted', $del['stale_reasons'][0]['code']);
        $this->assertSame('Name', $del['stale_reasons'][0]['name']);
        $this->assertFalse(sheetsGetProposal($pType['id'], $this->db)['stale']);
        $new = sheetsGetProposal($pNew['id'], $this->db);
        $this->assertSame([['code' => 'column_type_changed', 'column_id' => $this->cols['stage']['id'], 'name' => 'Stage', 'from' => 'single_select', 'to' => 'text']], $new['stale_reasons']);
        $this->assertFalse(sheetsGetProposal($pOk['id'], $this->db)['stale'], 'new rows only check columns');
        $this->assertSame('proposal.stale', $this->code(fn () => sheetsAcceptProposal($this->alice, $pNew['id'], null, $this->db)));
        $this->assertSame('proposal.stale', $this->code(fn () => sheetsAcceptProposal($this->alice, $pDel['id'], null, $this->db)));

        // Making the target a formula column also marks it stale.
        sheetsUpdateColumn($this->cols['amount']['id'], ['formula' => '= 1 + 1', 'expected_version' => $v], $this->alice['id'], $this->db);
        $f = sheetsGetProposal($pFormula['id'], $this->db);
        $this->assertSame('column_now_formula', $f['stale_reasons'][0]['code']);
    }

    public function testAgentCannotAcceptOrRejectOrUndo(): void
    {
        $r = $this->row();
        $p = $this->propose($this->bot, $r, ['name' => 'x']);
        sheetsSetAgentPolicy($this->bot2['id'], null, 'full_manage', $this->db);
        foreach ([$this->bot, $this->bot2] as $agent) {
            $this->assertSame('auth.human_required', $this->code(fn () => sheetsAcceptProposal($agent, $p['id'], null, $this->db)));
            $this->assertSame('auth.human_required', $this->code(fn () => sheetsRejectProposal($agent, $p['id'], null, $this->db)));
            $this->assertSame('auth.human_required', $this->code(fn () => sheetsUndoRejectProposal($agent, $p['id'], $this->db)));
        }
        $this->assertSame('pending', sheetsGetProposal($p['id'], $this->db)['status']);
    }

    public function testRejectWithdrawAndUndoReject(): void
    {
        $r = $this->row();
        $a = $this->propose($this->bot, $r, ['name' => 'a']);
        $b = $this->propose($this->bot, $r, ['name' => 'b']);

        $this->assertSame('validation.invalid_review_note', $this->code(fn () => sheetsRejectProposal($this->alice, $a['id'], str_repeat('n', 2001), $this->db)));
        $rej = sheetsRejectProposal($this->alice, $a['id'], ' Not our customer. ', $this->db);
        $this->assertSame('rejected', $rej['status']);
        $this->assertSame('Not our customer.', $rej['review_note']);
        $this->assertSame('proposal.not_pending', $this->code(fn () => sheetsRejectProposal($this->alice, $a['id'], null, $this->db)));
        $this->assertSame('proposal.not_pending', $this->code(fn () => sheetsWithdrawProposal($this->bot, $a['id'], $this->db)));

        // Undo: only the same human, within 15 minutes.
        $this->assertSame('proposal.not_rejected_by_you', $this->code(fn () => sheetsUndoRejectProposal($this->bob, $a['id'], $this->db)));
        $this->assertSame('proposal.not_rejected_by_you', $this->code(fn () => sheetsUndoRejectProposal($this->alice, $b['id'], $this->db)));
        $this->assertSame('proposal.not_found', $this->code(fn () => sheetsUndoRejectProposal($this->alice, 999, $this->db)));
        $back = sheetsUndoRejectProposal($this->alice, $a['id'], $this->db);
        $this->assertSame('pending', $back['status']);
        $this->assertNull($back['reviewed_by_user_id']);
        $this->assertSame('', $back['review_note']);
        sheetsRejectProposal($this->alice, $a['id'], null, $this->db);
        $this->db->exec("UPDATE proposals SET reviewed_at = '2000-01-01T00:00:00Z' WHERE id = " . $a['id']);
        $this->assertSame('proposal.undo_expired', $this->code(fn () => sheetsUndoRejectProposal($this->alice, $a['id'], $this->db)));

        // Withdraw: author only.
        $this->assertSame('proposal.not_author', $this->code(fn () => sheetsWithdrawProposal($this->bot2, $b['id'], $this->db)));
        $this->assertSame('proposal.not_author', $this->code(fn () => sheetsWithdrawProposal($this->alice, $b['id'], $this->db)));
        $w = sheetsWithdrawProposal($this->bot, $b['id'], $this->db);
        $this->assertSame('withdrawn', $w['status']);
        $this->assertSame($this->bot['id'], $w['reviewed_by_user_id']);
        $this->assertSame('proposal.not_pending', $this->code(fn () => sheetsAcceptProposal($this->alice, $b['id'], null, $this->db)));

        $types = array_column(sheetsListOutboxEvents(['limit' => 200], $this->db), 'event_type');
        $this->assertSame(2, count(array_keys($types, 'proposal.rejected', true)));
        $this->assertContains('proposal.withdrawn', $types);
    }

    public function testListOrderFiltersAndTrashedWorkbooksHidden(): void
    {
        $r = $this->row();
        $p1 = $this->propose($this->bot, $r, ['name' => '1']);
        $p2 = $this->propose($this->bot2, $r, ['name' => '2']);
        $p3 = $this->propose($this->bot, $r, ['name' => '3']);
        $this->db->exec("UPDATE proposals SET created_at = '2026-01-01T00:00:03Z' WHERE id = {$p1['id']}");
        $this->db->exec("UPDATE proposals SET created_at = '2026-01-01T00:00:01Z' WHERE id = {$p2['id']}");
        $this->db->exec("UPDATE proposals SET created_at = '2026-01-01T00:00:02Z' WHERE id = {$p3['id']}");
        sheetsRejectProposal($this->alice, $p2['id'], null, $this->db);

        $this->assertSame([$p3['id'], $p1['id'], $p2['id']], array_column(sheetsListProposals([], $this->db), 'id'), 'pending oldest first, then decided');
        $this->assertSame([$p3['id'], $p1['id']], array_column(sheetsListProposals(['status' => 'pending'], $this->db), 'id'));
        $this->assertSame([$p2['id']], array_column(sheetsListProposals(['status' => 'rejected'], $this->db), 'id'));
        $this->assertSame([$p1['id']], array_column(sheetsListProposals(['limit' => 1, 'offset' => 1], $this->db), 'id'));
        $this->assertSame([$p2['id']], array_column(sheetsListProposals(['created_by_user_id' => $this->bot2['id']], $this->db), 'id'));
        $this->assertCount(3, sheetsListProposals(['wb' => (string)$this->wb], $this->db));
        $this->assertSame('validation.invalid_status', $this->code(fn () => sheetsListProposals(['status' => 'open'], $this->db)));
        $this->assertSame('validation.invalid_workbook_id', $this->code(fn () => sheetsListProposals(['workbook_id' => 'x'], $this->db)));

        // Another workbook's proposals; then trash ours.
        $wb2 = sheetsCreateWorkbook(['title' => 'Other'], $this->alice['id'], $this->db)['id'];
        $t2 = sheetsCreateTable($wb2, ['name' => 'T', 'expected_version' => 1], $this->alice['id'], $this->db)['table']['id'];
        sheetsCreateColumn($t2, ['name' => 'Name', 'expected_version' => 2], $this->alice['id'], $this->db);
        $other = sheetsSubmitProposal($this->bot, ['proposal_type' => 'row_patch', 'workbook_id' => $wb2, 'table_id' => $t2, 'cells' => ['name' => 'z']], $this->db);
        $this->assertCount(1, sheetsListProposals(['workbook_id' => $wb2], $this->db));
        sheetsTrashWorkbook($this->wb, $this->alice['id'], null, $this->db);
        $this->assertSame([$other['id']], array_column(sheetsListProposals([], $this->db), 'id'));
        $this->assertSame([], sheetsListProposals(['workbook_id' => $this->wb], $this->db));
        $this->assertSame(4, $this->sqlCount('SELECT COUNT(*) FROM proposals'), 'hidden, not deleted');
        // get-proposal still returns it, flagged; accept/reject refuse.
        $g = sheetsGetProposal($p1['id'], $this->db);
        $this->assertTrue($g['workbook_trashed']);
        $this->assertSame('workbook.trashed', $this->code(fn () => sheetsAcceptProposal($this->alice, $p1['id'], null, $this->db)));
        $this->assertSame('workbook.trashed', $this->code(fn () => sheetsRejectProposal($this->alice, $p1['id'], null, $this->db)));
        // Undo-reject refuses a trashed workbook too.
        $this->assertSame('workbook.trashed', $this->code(fn () => sheetsUndoRejectProposal($this->alice, $p2['id'], $this->db)));
        sheetsRestoreWorkbook($this->wb, $this->alice['id'], $this->db);
        $this->assertCount(4, sheetsListProposals([], $this->db));
    }

    public function testDeletingRowOrTableCascadesItsProposals(): void
    {
        $r1 = $this->row();
        $r2 = $this->row();
        $p1 = $this->propose($this->bot, $r1, ['name' => 'x']);
        $p2 = $this->propose($this->bot, $r2, ['name' => 'y']);
        sheetsSubmitProposal($this->bot, ['proposal_type' => 'row_patch', 'workbook_id' => $this->wb, 'table_id' => $this->tid, 'cells' => ['name' => 'z']], $this->db);
        sheetsDeleteRow($r1['id'], ['expected_version' => 1], $this->alice['id'], $this->db);
        $this->assertSame('proposal.not_found', $this->code(fn () => sheetsGetProposal($p1['id'], $this->db)));
        $this->assertSame(2, $this->sqlCount('SELECT COUNT(*) FROM proposals'));
        sheetsDeleteTable($this->tid, ['expected_version' => $this->wbVersion()], $this->alice['id'], $this->db);
        $this->assertSame('proposal.not_found', $this->code(fn () => sheetsGetProposal($p2['id'], $this->db)));
        $this->assertSame(0, $this->sqlCount('SELECT COUNT(*) FROM proposals'));
    }

    public function testIdHelpersRejectBulk(): void
    {
        $this->assertSame(5, sheetsProposalIdFromInput(['id' => 5]));
        $this->assertSame(6, sheetsProposalIdFromInput(['proposal_id' => '6']));
        foreach ([['id' => [1, 2]], ['proposal_id' => [1]], ['ids' => [1, 2]], ['proposal_ids' => [1]], [1, 2]] as $in) {
            $this->assertSame('proposal.bulk_not_supported', $this->code(fn () => sheetsProposalIdFromInput($in)));
        }
        $this->assertSame('validation.missing_id', $this->code(fn () => sheetsProposalIdFromInput([])));
    }

    public function testRateLimitedExceptionMapsTo429(): void
    {
        try {
            sheetsApiHandleException(new \SheetsRateLimitedException('slow down', 'proposal.rate_limited', ['max_proposals_per_hour' => 20]));
            $this->fail('expected response');
        } catch (\SheetsApiResponse $r) {
            $this->assertSame(429, $r->status);
            $this->assertSame('proposal.rate_limited', $r->body['error_object']['code']);
            $this->assertSame(20, $r->body['error_object']['details']['max_proposals_per_hour']);
        }
    }

    public function testDecodePatchToleratesJunk(): void
    {
        $d = sheetsDecodeProposalPatch('not json');
        $this->assertSame(['cells' => [], 'columns' => [], 'applied_row_id' => null], $d);
    }
}
