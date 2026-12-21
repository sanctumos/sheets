<?php
declare(strict_types=1);

namespace SanctumSheets\Tests\Integration;

use GuzzleHttp\Client;
use PDO;
use SanctumSheets\Tests\TestCase;
use Symfony\Component\Process\Process;

final class ProposalsOutboxApiTest extends TestCase
{
    private ?Process $server = null;
    private ?Process $receiver = null;
    private string $base = '';
    private string $dbPath = '';
    private string $adminKey = '';
    private string $memberKey = '';
    private string $botKey = '';
    private string $bot2Key = '';
    private array $bot = [];
    private array $bot2 = [];
    private int $wb = 0;
    private int $tid = 0;
    /** @var array<string,int> slug => column id */
    private array $cols = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->dbPath = $this->tmpDir . '/api.db';
        [$code] = $this->runCli(['--username=admin', '--email=admin@example.com', '--password=admin-pass-123'], ['SHEETS_DB_PATH' => $this->dbPath]);
        $this->assertSame(0, $code);
        [$this->server, $this->base] = $this->startPublicPhpServer(['SHEETS_DB_PATH' => $this->dbPath, 'SHEETS_ALLOW_LOCAL_WEBHOOKS' => '1']);
        $jar = new \GuzzleHttp\Cookie\CookieJar();
        $c = $this->client($jar);
        $login = $this->j($c->post('/api/session-login.php', ['json' => ['username' => 'admin', 'password' => 'admin-pass-123']]));
        $res = $c->post('/api/create-api-key.php', ['json' => ['name' => 'k'], 'headers' => ['X-CSRF-Token' => $login['data']['csrf_token']]]);
        $this->adminKey = $this->j($res)['data']['api_key']['api_key'];
        $member = $this->mkUser(['username' => 'mem', 'email' => 'mem@example.com', 'password' => 'password-123']);
        $this->memberKey = $this->mkKey($member['id']);
        $this->bot = $this->mkUser(['username' => 'scout', 'email' => 'scout@example.com', 'account_type' => 'agent']);
        $this->botKey = $this->mkKey($this->bot['id']);
        $this->bot2 = $this->mkUser(['username' => 'ranger', 'email' => 'ranger@example.com', 'account_type' => 'agent']);
        $this->bot2Key = $this->mkKey($this->bot2['id']);

        [, $b] = $this->call('POST', '/api/create-workbook.php', $this->adminKey, ['title' => 'Pipeline']);
        $this->wb = $b['data']['workbook']['id'];
        [, $b] = $this->call('POST', '/api/create-table.php', $this->adminKey, ['workbook_id' => $this->wb, 'name' => 'Deals', 'expected_version' => 1]);
        $this->tid = $b['data']['table']['id'];
        $v = $b['data']['workbook']['version'];
        foreach ([['name' => 'Name'], ['name' => 'Amount', 'col_type' => 'number'], ['name' => 'Double', 'col_type' => 'number', 'formula' => '= [Amount] * 2']] as $def) {
            [$s, $b] = $this->call('POST', '/api/create-column.php', $this->adminKey, $def + ['table_id' => $this->tid, 'expected_version' => $v]);
            $this->assertSame(201, $s, json_encode($b));
            $v = $b['data']['workbook']['version'];
            $this->cols[$b['data']['column']['slug']] = $b['data']['column']['id'];
        }
    }

    protected function tearDown(): void
    {
        foreach (['server', 'receiver'] as $p) {
            if ($this->$p !== null) {
                $this->$p->stop(2, SIGKILL);
                $this->$p = null;
            }
        }
        parent::tearDown();
    }

    private function client(\GuzzleHttp\Cookie\CookieJar|false $jar = false): Client
    {
        return new Client(['base_uri' => $this->base, 'http_errors' => false, 'timeout' => 10, 'cookies' => $jar]);
    }

    private function j($res): array
    {
        $d = json_decode((string)$res->getBody(), true);
        $this->assertIsArray($d, (string)$res->getBody());
        return $d;
    }

    private function mkUser(array $data): array
    {
        [$s, $b] = $this->call('POST', '/api/create-user.php', $this->adminKey, $data);
        $this->assertSame(201, $s, json_encode($b));
        return $b['data']['user'];
    }

    private function mkKey(int $userId): string
    {
        [$s, $b] = $this->call('POST', '/api/create-api-key.php', $this->adminKey, ['name' => 'u', 'user_id' => $userId]);
        $this->assertSame(201, $s, json_encode($b));
        return $b['data']['api_key']['api_key'];
    }

    /** @return array{0:int,1:array} */
    private function call(string $method, string $path, ?string $key, mixed $data = []): array
    {
        $opts = ['headers' => $key === null ? [] : ['X-API-Key' => $key]];
        if ($method === 'POST') {
            $opts['json'] = $data;
        } else {
            $opts['query'] = $data;
        }
        $res = $this->client()->request($method, $path, $opts);
        return [$res->getStatusCode(), $this->j($res)];
    }

    private function row(array $cells = []): array
    {
        [$s, $b] = $this->call('POST', '/api/create-row.php', $this->adminKey, ['table_id' => $this->tid, 'cells' => $cells]);
        $this->assertSame(201, $s, json_encode($b));
        return $b['data']['row'];
    }

    /** @return array{0:int,1:array} */
    private function propose(string $key, array $row, array $cells, array $extra = []): array
    {
        return $this->call('POST', '/api/create-proposal.php', $key, $extra + [
            'proposal_type' => 'cell_patch', 'workbook_id' => $this->wb, 'table_id' => $this->tid,
            'row_id' => $row['id'], 'base_version' => $row['version'], 'cells' => $cells, 'rationale' => 'Per the email.',
        ]);
    }

    private function sql(string $q): mixed
    {
        return (new PDO('sqlite:' . $this->dbPath))->query($q)->fetchColumn();
    }

    public function testSubmitPolicyValidationAndRateLimit(): void
    {
        $r = $this->row(['name' => 'Acme', 'amount' => '10']);
        [$s, $b] = $this->propose($this->botKey, $r, ['amount' => '25']);
        $this->assertSame(201, $s, json_encode($b));
        $p = $b['data']['proposal'];
        $this->assertSame('pending', $p['status']);
        $this->assertSame(['id' => $this->bot['id'], 'username' => 'scout', 'account_type' => 'agent'], $p['author']);
        $this->assertSame('25', $p['cells'][(string)$this->cols['amount']]);
        $this->assertSame('proposal.submit', $this->sql("SELECT action FROM audit_logs WHERE entity_type = 'proposal'"));

        [$s, $b] = $this->call('POST', '/api/create-proposal.php', null, []);
        $this->assertSame(401, $s);
        [$s, $b] = $this->call('GET', '/api/create-proposal.php', $this->botKey);
        $this->assertSame(405, $s);

        // Formula target -> 422, nothing inserted.
        [$s, $b] = $this->propose($this->botKey, $r, ['double' => '7']);
        $this->assertSame(422, $s);
        $this->assertSame('formula.read_only', $b['error_object']['code']);
        // Stale base -> 409 with live row.
        [$s, $b] = $this->propose($this->botKey, ['id' => $r['id'], 'version' => 9], ['amount' => '1']);
        $this->assertSame(409, $s);
        $this->assertSame('proposal.stale', $b['error_object']['code']);
        $this->assertSame(1, $b['current_version']);
        $this->assertSame($r['id'], $b['row']['id']);
        // Validation / not-found.
        [$s, $b] = $this->propose($this->botKey, $r, []);
        $this->assertSame(400, $s);
        [$s, $b] = $this->propose($this->botKey, ['id' => 99999, 'version' => 1], ['amount' => '1']);
        $this->assertSame(404, $s);
        $this->assertSame('row.not_found', $b['error_object']['code']);
        // Bulk create body is rejected.
        [$s, $b] = $this->call('POST', '/api/create-proposal.php', $this->botKey, [['proposal_type' => 'cell_patch'], ['proposal_type' => 'cell_patch']]);
        $this->assertSame(400, $s);
        $this->assertSame('proposal.bulk_not_supported', $b['error_object']['code']);
        $this->assertSame(1, (int)$this->sql('SELECT COUNT(*) FROM proposals'));

        // read_only -> 403.
        [$s] = $this->call('POST', '/api/set-agent-policy.php', $this->adminKey, ['agent_user_id' => $this->bot2['id'], 'level' => 'read_only']);
        $this->assertSame(200, $s);
        [$s, $b] = $this->propose($this->bot2Key, $r, ['amount' => '1']);
        $this->assertSame(403, $s);
        $this->assertSame('policy.proposal_denied', $b['error_object']['code']);

        // Hourly cap 1 -> second submit 429.
        [$s] = $this->call('POST', '/api/set-agent-policy.php', $this->adminKey, ['agent_user_id' => $this->bot['id'], 'level' => 'propose', 'max_proposals_per_hour' => 1]);
        $this->assertSame(200, $s);
        [$s, $b] = $this->propose($this->botKey, $r, ['amount' => '26']);
        $this->assertSame(429, $s);
        $this->assertSame('proposal.rate_limited', $b['error_object']['code']);
        // Humans are not capped.
        [$s] = $this->propose($this->memberKey, $r, ['amount' => '27']);
        $this->assertSame(201, $s);
    }

    public function testAcceptEditAcceptRejectWithdrawAndAgentsCannotDecide(): void
    {
        $r = $this->row(['name' => 'Acme', 'amount' => '10']);
        [, $b] = $this->propose($this->botKey, $r, ['amount' => '21']);
        $p = $b['data']['proposal'];
        [, $wbBefore] = $this->call('GET', '/api/get-workbook.php', $this->adminKey, ['id' => $this->wb]);
        $v0 = $wbBefore['data']['workbook']['version'];

        foreach ([$this->botKey, $this->bot2Key] as $agent) {
            [$s, $b] = $this->call('POST', '/api/accept-proposal.php', $agent, ['id' => $p['id']]);
            $this->assertSame(403, $s);
            $this->assertSame('auth.human_required', $b['error_object']['code']);
            [$s, $b] = $this->call('POST', '/api/reject-proposal.php', $agent, ['id' => $p['id']]);
            $this->assertSame(403, $s);
        }
        // No bulk: an array of ids is refused.
        [$s, $b] = $this->call('POST', '/api/accept-proposal.php', $this->adminKey, ['id' => [$p['id'], $p['id']]]);
        $this->assertSame(400, $s);
        $this->assertSame('proposal.bulk_not_supported', $b['error_object']['code']);
        [$s, $b] = $this->call('POST', '/api/reject-proposal.php', $this->adminKey, ['ids' => [$p['id']]]);
        $this->assertSame(400, $s);
        $this->assertSame('pending', $this->sql('SELECT status FROM proposals WHERE id = ' . $p['id']));

        [$s, $b] = $this->call('POST', '/api/accept-proposal.php', $this->adminKey, ['id' => $p['id']]);
        $this->assertSame(200, $s, json_encode($b));
        $this->assertSame('accepted', $b['data']['proposal']['status']);
        $this->assertSame(2, $b['data']['row']['version']);
        $this->assertSame('42', $b['data']['row']['cells'][(string)$this->cols['double']]);
        $this->assertSame($v0 + 1, $b['data']['workbook']['version']);
        $this->assertSame("Accepted scout's proposal", $b['data']['revision']['change_summary']);
        [, $revs] = $this->call('GET', '/api/list-workbook-revisions.php', $this->adminKey, ['workbook_id' => $this->wb]);
        $this->assertStringContainsString('Accepted', $revs['data']['revisions'][0]['change_summary']);
        [$s, $b] = $this->call('POST', '/api/accept-proposal.php', $this->adminKey, ['id' => $p['id']]);
        $this->assertSame(409, $s);
        $this->assertSame('proposal.not_pending', $b['error_object']['code']);

        // Stale accept -> 409, cells unchanged; Edit & Accept with live expected_version works.
        [, $b] = $this->propose($this->botKey, ['id' => $r['id'], 'version' => 2], ['amount' => '99']);
        $stale = $b['data']['proposal'];
        [$s] = $this->call('POST', '/api/update-row.php', $this->adminKey, ['id' => $r['id'], 'expected_version' => 2, 'cells' => ['name' => 'Acme Co']]);
        $this->assertSame(200, $s);
        [, $g] = $this->call('GET', '/api/get-proposal.php', $this->memberKey, ['id' => $stale['id']]);
        $this->assertTrue($g['data']['proposal']['stale']);
        $this->assertSame(3, $g['data']['proposal']['live_version']);
        [$s, $b] = $this->call('POST', '/api/accept-proposal.php', $this->adminKey, ['proposal_id' => $stale['id']]);
        $this->assertSame(409, $s);
        $this->assertSame('proposal.stale', $b['error_object']['code']);
        $this->assertSame(3, $b['current_version']);
        [, $row] = $this->call('GET', '/api/get-row.php', $this->adminKey, ['id' => $r['id']]);
        $this->assertSame('21', $row['data']['row']['cells'][(string)$this->cols['amount']]);
        [$s, $b] = $this->call('POST', '/api/accept-proposal.php', $this->adminKey, ['id' => $stale['id'], 'cells' => ['amount' => '50'], 'expected_version' => 2]);
        $this->assertSame(409, $s);
        $this->assertSame('row.version_conflict', $b['error_object']['code']);
        [$s, $b] = $this->call('POST', '/api/accept-proposal.php', $this->adminKey, ['id' => $stale['id'], 'cells' => ['amount' => '50'], 'expected_version' => 3]);
        $this->assertSame(200, $s, json_encode($b));
        $this->assertSame('50', $b['data']['row']['cells'][(string)$this->cols['amount']]);
        $this->assertSame('100', $b['data']['row']['cells'][(string)$this->cols['double']]);

        // Reject (+ undo) and withdraw.
        [, $b] = $this->propose($this->botKey, ['id' => $r['id'], 'version' => 4], ['name' => 'X']);
        $rej = $b['data']['proposal'];
        [, $b] = $this->propose($this->botKey, ['id' => $r['id'], 'version' => 4], ['name' => 'Y']);
        $wd = $b['data']['proposal'];
        [$s, $b] = $this->call('POST', '/api/reject-proposal.php', $this->adminKey, ['id' => $rej['id'], 'review_note' => 'Wrong customer.']);
        $this->assertSame(200, $s, json_encode($b));
        $this->assertSame('rejected', $b['data']['proposal']['status']);
        $this->assertSame('Wrong customer.', $b['data']['proposal']['review_note']);
        [$s, $b] = $this->call('POST', '/api/undo-reject-proposal.php', $this->adminKey, ['id' => $rej['id']]);
        $this->assertSame(200, $s, json_encode($b));
        $this->assertSame('pending', $b['data']['proposal']['status']);
        [$s, $b] = $this->call('POST', '/api/withdraw-proposal.php', $this->bot2Key, ['id' => $wd['id']]);
        $this->assertSame(403, $s);
        $this->assertSame('proposal.not_author', $b['error_object']['code']);
        [$s, $b] = $this->call('POST', '/api/withdraw-proposal.php', $this->botKey, ['id' => $wd['id']]);
        $this->assertSame(200, $s);
        $this->assertSame('withdrawn', $b['data']['proposal']['status']);
        [$s, $b] = $this->call('GET', '/api/get-proposal.php', $this->botKey, ['id' => 99999]);
        $this->assertSame(404, $s);
        $this->assertSame('proposal.not_found', $b['error_object']['code']);

        $actions = (new PDO('sqlite:' . $this->dbPath))->query("SELECT action FROM audit_logs WHERE entity_type = 'proposal'")->fetchAll(PDO::FETCH_COLUMN);
        foreach (['proposal.accept', 'proposal.reject', 'proposal.undo_reject', 'proposal.withdraw'] as $a) {
            $this->assertContains($a, $actions);
        }
    }

    public function testListOrderingTrashedHiddenAndRowDeleteCascade(): void
    {
        $r1 = $this->row(['name' => 'A']);
        $r2 = $this->row(['name' => 'B']);
        [, $b] = $this->propose($this->botKey, $r1, ['name' => 'A1']);
        $p1 = $b['data']['proposal'];
        [, $b] = $this->propose($this->bot2Key, $r2, ['name' => 'B1']);
        $p2 = $b['data']['proposal'];
        [, $b] = $this->call('POST', '/api/create-proposal.php', $this->botKey, ['proposal_type' => 'row_patch', 'wb' => $this->wb, 'table_id' => $this->tid, 'cells' => ['name' => 'New']]);
        $p3 = $b['data']['proposal'];
        $this->assertNull($p3['row_id']);
        $this->call('POST', '/api/reject-proposal.php', $this->adminKey, ['id' => $p1['id']]);

        [$s, $b] = $this->call('GET', '/api/list-proposals.php', $this->botKey);
        $this->assertSame(200, $s);
        $this->assertSame([$p2['id'], $p3['id'], $p1['id']], array_column($b['data']['proposals'], 'id'));
        $this->assertSame(3, $b['meta']['count']);
        [, $b] = $this->call('GET', '/api/list-proposals.php', $this->botKey, ['status' => 'pending', 'wb' => $this->wb]);
        $this->assertSame([$p2['id'], $p3['id']], array_column($b['data']['proposals'], 'id'));
        [$s, $b] = $this->call('GET', '/api/list-proposals.php', $this->botKey, ['status' => 'nope']);
        $this->assertSame(400, $s);
        $this->assertSame('validation.invalid_status', $b['error_object']['code']);
        [$s] = $this->call('GET', '/api/list-proposals.php', null);
        $this->assertSame(401, $s);

        // Deleting a row discards its pending proposal (B6).
        [$s] = $this->call('POST', '/api/delete-row.php', $this->adminKey, ['id' => $r2['id'], 'expected_version' => 1]);
        $this->assertSame(200, $s);
        [$s] = $this->call('GET', '/api/get-proposal.php', $this->adminKey, ['id' => $p2['id']]);
        $this->assertSame(404, $s);

        // Trashed workbook: hidden from lists, still gettable (flagged), accept refuses.
        [$s] = $this->call('POST', '/api/delete-workbook.php', $this->adminKey, ['id' => $this->wb]);
        $this->assertSame(200, $s);
        [, $b] = $this->call('GET', '/api/list-proposals.php', $this->adminKey);
        $this->assertSame([], $b['data']['proposals']);
        $this->assertSame(2, (int)$this->sql('SELECT COUNT(*) FROM proposals'));
        [$s, $b] = $this->call('GET', '/api/get-proposal.php', $this->adminKey, ['id' => $p3['id']]);
        $this->assertSame(200, $s);
        $this->assertTrue($b['data']['proposal']['workbook_trashed']);
        [$s, $b] = $this->call('POST', '/api/accept-proposal.php', $this->adminKey, ['id' => $p3['id']]);
        $this->assertSame(409, $s);
        $this->assertSame('workbook.trashed', $b['error_object']['code']);
        [$s, $b] = $this->propose($this->botKey, $r1, ['name' => 'Z'], ['base_version' => 1]);
        $this->assertSame(409, $s);
        $this->assertSame('workbook.trashed', $b['error_object']['code']);
    }

    public function testOutboxListAckAndWebhookCrud(): void
    {
        $r = $this->row();
        [, $b] = $this->propose($this->botKey, $r, ['name' => 'x']);
        $pid = $b['data']['proposal']['id'];

        [$s, $b] = $this->call('GET', '/api/list-outbox.php', $this->botKey, ['event_type' => 'proposal.submitted']);
        $this->assertSame(200, $s);
        $this->assertCount(1, $b['data']['events']);
        $ev = $b['data']['events'][0];
        $this->assertSame($pid, $ev['payload']['proposal_id']);
        $this->assertSame($ev['id'], $b['meta']['last_id']);
        [, $all] = $this->call('GET', '/api/list-outbox.php', $this->botKey, ['limit' => 200]);
        $types = array_column($all['data']['events'], 'event_type');
        $this->assertSame('workbook.created', $types[0]);
        $this->assertContains('workbook.updated', $types);
        [, $since] = $this->call('GET', '/api/list-outbox.php', $this->botKey, ['since_id' => $ev['id']]);
        $this->assertSame([], $since['data']['events']);
        $this->assertNull($since['meta']['last_id']);
        [$s] = $this->call('GET', '/api/list-outbox.php', null);
        $this->assertSame(401, $s);

        [$s, $a1] = $this->call('POST', '/api/ack-outbox.php', $this->botKey, ['event_id' => $ev['id']]);
        $this->assertSame(200, $s);
        [$s, $a2] = $this->call('POST', '/api/ack-outbox.php', $this->memberKey, ['id' => $ev['id']]);
        $this->assertSame(200, $s);
        $this->assertSame($a1['data']['event']['acked_at'], $a2['data']['event']['acked_at']);
        $this->assertSame($this->bot['id'], $a2['data']['event']['acked_by_user_id']);
        [$s] = $this->call('POST', '/api/ack-outbox.php', $this->botKey, ['event_id' => 99999]);
        $this->assertSame(404, $s);
        [$s, $b] = $this->call('POST', '/api/ack-outbox.php', $this->botKey, ['event_id' => [1, 2]]);
        $this->assertSame(400, $s);
        [, $un] = $this->call('GET', '/api/list-outbox.php', $this->botKey, ['unacked' => '1', 'limit' => 200]);
        $this->assertNotContains($ev['id'], array_column($un['data']['events'], 'id'));

        // Webhooks: admin human only; secret returned once.
        foreach ([$this->memberKey, $this->botKey] as $k) {
            [$s, $b] = $this->call('POST', '/api/create-webhook.php', $k, ['url' => 'https://93.184.216.34/h']);
            $this->assertSame(403, $s);
            $this->assertSame('auth.forbidden', $b['error_object']['code']);
            [$s] = $this->call('GET', '/api/list-webhooks.php', $k);
            $this->assertSame(403, $s);
            [$s] = $this->call('POST', '/api/update-webhook.php', $k, ['id' => 1, 'name' => 'x']);
            $this->assertSame(403, $s);
            [$s] = $this->call('POST', '/api/delete-webhook.php', $k, ['id' => 1]);
            $this->assertSame(403, $s);
        }
        [$s, $b] = $this->call('POST', '/api/create-webhook.php', $this->adminKey, ['url' => 'https://93.184.216.34/h', 'events' => ['proposal.*']]);
        $this->assertSame(201, $s, json_encode($b));
        $hook = $b['data']['webhook'];
        $this->assertStringStartsWith('whsec_', $hook['secret']);
        [$s, $b] = $this->call('GET', '/api/list-webhooks.php', $this->adminKey);
        $this->assertSame(200, $s);
        $this->assertSame(1, $b['meta']['count']);
        $this->assertArrayNotHasKey('secret', $b['data']['webhooks'][0]);
        $this->assertStringNotContainsString($hook['secret'], json_encode($b));
        [$s, $b] = $this->call('POST', '/api/update-webhook.php', $this->adminKey, ['id' => $hook['id'], 'events' => 'workbook.*', 'is_active' => false]);
        $this->assertSame(200, $s);
        $this->assertSame(['workbook.*'], $b['data']['webhook']['events']);
        $this->assertFalse($b['data']['webhook']['is_active']);
        $this->assertArrayNotHasKey('secret', $b['data']['webhook']);
        [$s, $b] = $this->call('POST', '/api/create-webhook.php', $this->adminKey, ['url' => 'ftp://x']);
        $this->assertSame(400, $s);
        $this->assertSame('validation.invalid_url', $b['error_object']['code']);
        [$s, $b] = $this->call('POST', '/api/delete-webhook.php', $this->adminKey, ['id' => $hook['id']]);
        $this->assertSame(200, $s);
        $this->assertTrue($b['data']['deleted']);
        [$s] = $this->call('POST', '/api/delete-webhook.php', $this->adminKey, ['id' => $hook['id']]);
        $this->assertSame(404, $s);
    }

    public function testDispatchCliDeliversSignedPayloadToLocalReceiver(): void
    {
        // Tiny receiver: logs headers + raw body as one JSON line, answers 204.
        $log = $this->tmpDir . '/hits.jsonl';
        $router = $this->tmpDir . '/recv.php';
        file_put_contents($router, '<?php file_put_contents(' . var_export($log, true) . ', json_encode(["sig" => $_SERVER["HTTP_X_SHEETS_SIGNATURE"] ?? null, '
            . '"event" => $_SERVER["HTTP_X_SHEETS_EVENT"] ?? null, "ts" => $_SERVER["HTTP_X_SHEETS_TIMESTAMP"] ?? null, '
            . '"body" => file_get_contents("php://input")]) . "\n", FILE_APPEND); http_response_code(204);');
        $sock = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int)substr(strrchr((string)stream_socket_get_name($sock, false), ':'), 1);
        fclose($sock);
        $this->receiver = new Process([PHP_BINARY, '-S', "127.0.0.1:$port", $router]);
        $this->receiver->start();
        $deadline = microtime(true) + 5;
        while (microtime(true) < $deadline && @fsockopen('127.0.0.1', $port) === false) {
            usleep(50000);
        }

        [$s, $b] = $this->call('POST', '/api/create-webhook.php', $this->adminKey, ['url' => "http://127.0.0.1:$port/hook", 'events' => ['proposal.*']]);
        $this->assertSame(201, $s, json_encode($b));
        $secret = $b['data']['webhook']['secret'];
        $r = $this->row();
        [$s] = $this->propose($this->botKey, $r, ['name' => 'x']);
        $this->assertSame(201, $s);

        $env = ['SHEETS_DB_PATH' => $this->dbPath, 'SHEETS_ALLOW_LOCAL_WEBHOOKS' => '1'];
        [$code, $out, $err] = $this->runPhp(__DIR__ . '/../../../tools/dispatch-outbox.php', ['--limit=100'], $env);
        $this->assertSame(0, $code, $out . $err);
        $this->assertMatchesRegularExpression('/1 delivered/', $out);
        $hits = array_map(fn ($l) => json_decode($l, true), file($log, FILE_IGNORE_NEW_LINES) ?: []);
        $this->assertCount(1, $hits, 'only the proposal.* event is delivered');
        $this->assertSame('proposal.submitted', $hits[0]['event']);
        $this->assertSame('sha256=' . hash_hmac('sha256', $hits[0]['body'], $secret), $hits[0]['sig']);
        $this->assertMatchesRegularExpression('/^\d+$/', (string)$hits[0]['ts']);
        $this->assertSame('proposal.submitted', json_decode($hits[0]['body'], true)['event']);

        [, $hooks] = $this->call('GET', '/api/list-webhooks.php', $this->adminKey);
        $this->assertSame(204, $hooks['data']['webhooks'][0]['last_status_code']);
        $this->assertNotNull($hooks['data']['webhooks'][0]['last_delivered_at']);

        // Re-running delivers nothing new.
        [$code, $out] = $this->runPhp(__DIR__ . '/../../../tools/dispatch-outbox.php', [], $env);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Processed 0 events', $out);
        $this->assertCount(1, file($log) ?: []);
    }
}
