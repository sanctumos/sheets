<?php
declare(strict_types=1);

namespace SanctumSheets\Tests\Integration;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use SanctumSheets\Tests\TestCase;
use Symfony\Component\Process\Process;

/**
 * P5-3 over real HTTP (php -S child, stopped in tearDown): the Proposals page and its one-card POSTs (Accept + Undo,
 * Reject + Undo + "Tell {agent} why", stale 409 in place), Edit & Accept, and the Agents screen's Save policy — all
 * with the session cookie and CSRF.
 */
final class ProposalsPageHttpTest extends TestCase
{
    private ?Process $server = null;
    private string $base = '';
    private string $dbPath = '';
    /** @var array<string,mixed> */
    private array $seed = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->dbPath = $this->tmpDir . '/proposals.db';
        $seed = <<<'PHP'
require $argv[1] . '/public/includes/proposals.php';
$db = sheetsGetDb();
$admin = sheetsCreateUser(['username' => 'mark', 'email' => 'mark@example.com', 'password' => 'password-123', 'role' => 'admin'], $db);
$scout = sheetsCreateUser(['username' => 'scout', 'display_name' => 'Scout', 'email' => 'scout@example.com', 'account_type' => 'agent'], $db);
$made = sheetsCreateWorkbookForUi($admin['id'], 'Q4 pipeline', $db);
$wb = $made['workbook']['id'];
$t = $made['table']['id'];
$amount = sheetsCreateColumn($t, ['name' => 'Amount', 'col_type' => 'number', 'expected_version' => sheetsRequireWorkbook($wb, false, $db)['version']], $admin['id'], $db)['column'];
sheetsUpdateRow($made['row']['id'], ['cells' => ['name' => 'Acme', 'amount' => '10'], 'expected_version' => 1], $admin['id'], $db);
$beta = sheetsCreateRow($t, ['cells' => ['name' => 'Beta', 'amount' => '5']], $admin['id'], $db);
$mk = function (int $rowId, array $cells) use ($scout, $wb, $t, $db) {
    return sheetsSubmitProposal($scout, ['proposal_type' => 'cell_patch', 'workbook_id' => $wb, 'table_id' => $t, 'row_id' => $rowId,
        'base_version' => sheetsRequireRow($rowId, $db)['version'], 'cells' => $cells], $db)['id'];
};
$a = $mk($made['row']['id'], ['amount' => '12']);
$b = $mk($beta['id'], ['amount' => '6']);
$stale = $mk($made['row']['id'], ['name' => 'Acme Corp']);
$edit = $mk($beta['id'], ['name' => 'Beta Ltd']);
echo json_encode(['wb' => $wb, 'acme' => $made['row']['id'], 'beta' => $beta['id'], 'amount' => $amount['id'], 'name' => $made['column']['id'],
    'a' => $a, 'b' => $b, 'stale' => $stale, 'edit' => $edit, 'scout' => $scout['id']]);
PHP;
        $p = new Process([PHP_BINARY, '-r', $seed, realpath(__DIR__ . '/../../..')], null, ['SHEETS_DB_PATH' => $this->dbPath]);
        $p->run();
        $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput() . $p->getOutput());
        $this->seed = json_decode($p->getOutput(), true);
        [$this->server, $this->base] = $this->startPublicPhpServer(['SHEETS_DB_PATH' => $this->dbPath]);
    }

    protected function tearDown(): void
    {
        if ($this->server !== null) {
            $this->server->stop(2, SIGKILL);
            $this->server = null;
        }
        parent::tearDown();
    }

    /** @return array{0:Client,1:string} signed-in client + CSRF token */
    private function signIn(): array
    {
        $c = new Client(['base_uri' => $this->base, 'http_errors' => false, 'timeout' => 10, 'allow_redirects' => false, 'cookies' => new CookieJar()]);
        preg_match('/name="csrf_token" value="([0-9a-f]{64})"/', (string)$c->get('/admin/login.php')->getBody(), $m);
        $res = $c->post('/admin/login.php', ['form_params' => ['csrf_token' => $m[1], 'username' => 'mark', 'password' => 'password-123', 'next' => '/admin/proposals.php']]);
        $this->assertSame(303, $res->getStatusCode());
        $html = (string)$c->get('/admin/proposals.php')->getBody();
        $this->assertSame(1, preg_match('/<meta name="csrf-token" content="([0-9a-f]{64})">/', $html, $t));
        return [$c, $t[1]];
    }

    /** @return array{0:int,1:array} */
    private function act(Client $c, string $csrf, array $fields): array
    {
        $res = $c->post('/admin/proposals.php', ['form_params' => $fields + ['csrf_token' => $csrf], 'headers' => ['Accept' => 'application/json']]);
        $this->assertStringStartsWith('application/json', $res->getHeaderLine('Content-Type'));
        return [$res->getStatusCode(), json_decode((string)$res->getBody(), true)];
    }

    public function testProposalsFlowOverHttp(): void
    {
        [$c, $csrf] = $this->signIn();
        $s = $this->seed;
        // Make one card stale: the Acme row moves after the "stale" proposal was made... and after `a` too.
        // Accept `a` first (fresh), which bumps Acme's version and makes `stale` stale.
        $html = (string)$c->get('/admin/proposals.php')->getBody();
        $this->assertSame(4, substr_count($html, '<article class="sheet-proposal"'));
        $this->assertStringContainsString('data-proposals-count>4 waiting</p>', $html);

        [$st, $b] = $this->act($c, $csrf, ['action' => 'accept', 'id' => (string)$s['a']]);
        $this->assertSame(200, $st, json_encode($b));
        $this->assertSame("Accepted scout's proposal", $b['summary']);
        [$st, $b2] = $this->act($c, $csrf, ['action' => 'accept', 'id' => (string)$s['stale']]);
        $this->assertSame([409, 'proposal.stale'], [$st, $b2['code']]);
        $this->assertStringContainsString('data-stale="1"', $b2['html']);
        $this->assertStringContainsString(' disabled title="Row changed since this proposal', $b2['html']);
        // Undo the accept: Acme's amount goes back to 10.
        [$st, $u] = $this->act($c, $csrf, ['action' => 'undo_accept', 'workbook_id' => (string)$s['wb'], 'version' => (string)$b['undo_version'], 'expected_version' => (string)$b['workbook']['version']]);
        $this->assertSame(200, $st, json_encode($u));

        // Reject → Tell Scout why → Undo (note cleared).
        [$st, $r] = $this->act($c, $csrf, ['action' => 'reject', 'id' => (string)$s['b']]);
        $this->assertSame([200, 'Scout'], [$st, $r['agent']]);
        [$st] = $this->act($c, $csrf, ['action' => 'note', 'id' => (string)$s['b'], 'review_note' => 'Amount is final.']);
        $this->assertSame(200, $st);
        $json = json_decode((string)$c->get('/api/get-proposal.php?id=' . $s['b'])->getBody(), true);
        $this->assertSame(['rejected', 'Amount is final.'], [$json['proposal']['status'], $json['proposal']['review_note']]);
        [$st, $u] = $this->act($c, $csrf, ['action' => 'undo_reject', 'id' => (string)$s['b']]);
        $this->assertSame(200, $st);
        $this->assertStringContainsString('data-proposal-id="' . $s['b'] . '"', $u['html']);

        // Bad CSRF and bulk are refused.
        $res = $c->post('/admin/proposals.php', ['form_params' => ['action' => 'reject', 'id' => (string)$s['b'], 'csrf_token' => 'nope']]);
        $this->assertSame(403, $res->getStatusCode());
        [$st, $bulk] = $this->act($c, $csrf, ['action' => 'reject', 'ids' => [(string)$s['b'], (string)$s['edit']]]);
        $this->assertSame([400, 'proposal.bulk_not_supported'], [$st, $bulk['code']]);

        // Edit & Accept: the workbook opens with the draft data; Save & Accept applies the human's cells.
        $wbHtml = (string)$c->get('/admin/workbook.php?id=' . $s['wb'] . '&proposal=' . $s['edit'])->getBody();
        preg_match('#<script type="application/json" id="sheet-grid-data">(.*?)</script>#s', $wbHtml, $m);
        $review = json_decode($m[1], true)['review'];
        $this->assertSame($s['edit'], $review['id']);
        [$st, $e] = $this->act($c, $csrf, ['action' => 'accept', 'id' => (string)$s['edit'],
            'cells_json' => json_encode([(string)$s['name'] => 'Beta Holdings']), 'expected_version' => (string)$review['row']['version']]);
        $this->assertSame(200, $st, json_encode($e));
        $row = json_decode((string)$c->get('/api/get-row.php?id=' . $s['beta'])->getBody(), true)['row'];
        $this->assertSame('Beta Holdings', $row['cells'][(string)$s['name']] ?? $row['cells'][$s['name']]);

        $html = (string)$c->get('/admin/proposals.php')->getBody();
        $this->assertStringContainsString('data-proposals-count>2 waiting</p>', $html);
        $this->assertStringContainsString('<summary>Decided in the last 7 days (2)</summary>', $html);
    }

    public function testAgentsSavePolicyOverHttp(): void
    {
        [$c, $csrf] = $this->signIn();
        $html = (string)$c->get('/admin/agents.php')->getBody();
        $this->assertStringContainsString('Can propose cell and row changes; nothing ships without a human yes.', $html);
        $res = $c->post('/admin/agents.php', ['form_params' => ['csrf_token' => $csrf, 'action' => 'save_policy', 'agent_user_id' => (string)$this->seed['scout'],
            'level' => 'full_manage', 'confirm_full' => '1', 'max_proposals_per_hour' => '40', 'allow_public_share' => '1', 'active' => '1']]);
        $this->assertSame(303, $res->getStatusCode());
        $this->assertSame('/admin/agents.php', $res->getHeaderLine('Location'));
        $html = (string)$c->get('/admin/agents.php')->getBody();
        $this->assertStringContainsString('Saved Scout’s policy: Full control.', $html);
        $this->assertStringContainsString('data-level="full_manage" data-ever-full="1"', $html);
        $json = json_decode((string)$c->get('/api/get-agent-policy.php?agent_user_id=' . $this->seed['scout'])->getBody(), true);
        $this->assertSame('full_manage', $json['policy']['level'] ?? $json['level'] ?? null, json_encode($json));
    }
}
