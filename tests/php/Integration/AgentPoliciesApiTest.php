<?php
declare(strict_types=1);

namespace SanctumSheets\Tests\Integration;

use GuzzleHttp\Client;
use PDO;
use SanctumSheets\Tests\TestCase;
use Symfony\Component\Process\Process;

final class AgentPoliciesApiTest extends TestCase
{
    private ?Process $server = null;
    private string $base = '';
    private string $dbPath = '';
    private string $adminKey = '';
    private array $bot = [];
    private array $member = [];
    private string $memberKey = '';
    private string $botKey = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dbPath = $this->tmpDir . '/api.db';
        [$code] = $this->runCli(['--username=admin', '--email=admin@example.com', '--password=admin-pass-123'], ['SHEETS_DB_PATH' => $this->dbPath]);
        $this->assertSame(0, $code);
        [$this->server, $this->base] = $this->startPublicPhpServer(['SHEETS_DB_PATH' => $this->dbPath]);
        $jar = new \GuzzleHttp\Cookie\CookieJar();
        $c = $this->client($jar);
        $login = $this->j($c->post('/api/session-login.php', ['json' => ['username' => 'admin', 'password' => 'admin-pass-123']]));
        $res = $c->post('/api/create-api-key.php', ['json' => ['name' => 'k'], 'headers' => ['X-CSRF-Token' => $login['data']['csrf_token']]]);
        $this->adminKey = $this->j($res)['data']['api_key']['api_key'];
        $this->bot = $this->mkUser(['username' => 'bot', 'email' => 'bot@example.com', 'account_type' => 'agent']);
        $this->member = $this->mkUser(['username' => 'mem', 'email' => 'mem@example.com', 'password' => 'password-123']);
        $this->memberKey = $this->mkKey($this->member['id']);
        $this->botKey = $this->mkKey($this->bot['id']);
    }

    protected function tearDown(): void
    {
        if ($this->server !== null) {
            $this->server->stop(2, SIGKILL);
            $this->server = null;
        }
        foreach (glob($this->tmpDir . '/*') ?: [] as $f) {
            @unlink($f);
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
        $this->assertIsArray($d);
        return $d;
    }

    private function mkUser(array $data): array
    {
        $res = $this->client()->post('/api/create-user.php', ['json' => $data, 'headers' => ['X-API-Key' => $this->adminKey]]);
        $this->assertSame(201, $res->getStatusCode(), (string)$res->getBody());
        return $this->j($res)['data']['user'];
    }

    private function mkKey(int $userId): string
    {
        $res = $this->client()->post('/api/create-api-key.php', ['json' => ['name' => 'u', 'user_id' => $userId], 'headers' => ['X-API-Key' => $this->adminKey]]);
        $this->assertSame(201, $res->getStatusCode(), (string)$res->getBody());
        return $this->j($res)['data']['api_key']['api_key'];
    }

    private function call(string $method, string $path, ?string $key, array $data = []): array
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

    private function workbook(): int
    {
        [$s, $b] = $this->call('POST', '/api/create-workbook.php', $this->adminKey, ['title' => 'WB']);
        $this->assertSame(201, $s);
        return $b['data']['workbook']['id'];
    }

    public function testGetSeededPolicyAndDefaults(): void
    {
        [$s, $b] = $this->call('GET', '/api/get-agent-policy.php', $this->adminKey, ['agent_user_id' => $this->bot['id']]);
        $this->assertSame(200, $s);
        $this->assertSame('propose', $b['data']['policy']['level']);
        $this->assertSame(20, $b['data']['policy']['max_proposals_per_hour']);
        $this->assertFalse($b['data']['policy']['allow_public_share']);
        $this->assertSame('propose', $b['data']['effective_level']);
        $this->assertSame(20, $b['data']['effective_max_proposals_per_hour']);
        $this->assertFalse($b['data']['effective_allow_public_share']);
    }

    public function testSetUpsertDefaultsAndWorkbookOverride(): void
    {
        $wb = $this->workbook();
        $id = $this->bot['id'];
        [$s, $b] = $this->call('POST', '/api/set-agent-policy.php', $this->adminKey, ['agent_user_id' => $id, 'workbook_id' => $wb, 'level' => 'full_manage']);
        $this->assertSame(200, $s, json_encode($b));
        $this->assertSame(20, $b['data']['policy']['max_proposals_per_hour']);
        $this->assertFalse($b['data']['policy']['allow_public_share']);
        $pid = $b['data']['policy']['id'];
        [, $b2] = $this->call('POST', '/api/set-agent-policy.php', $this->adminKey, ['agent_user_id' => $id, 'workbook_id' => $wb, 'level' => 'full_manage', 'max_proposals_per_hour' => '50', 'allow_public_share' => true]);
        $this->assertSame($pid, $b2['data']['policy']['id']);
        [, $b3] = $this->call('POST', '/api/set-agent-policy.php', $this->adminKey, ['agent_user_id' => $id, 'workbook_id' => $wb, 'level' => 'propose']);
        $this->assertSame(50, $b3['data']['policy']['max_proposals_per_hour']);
        $this->assertTrue($b3['data']['policy']['allow_public_share']);

        [, $g] = $this->call('GET', '/api/get-agent-policy.php', $this->adminKey, ['agent_user_id' => $id, 'workbook_id' => $wb]);
        $this->assertSame('propose', $g['data']['effective_level']);
        [, $l] = $this->call('GET', '/api/list-agent-policies.php', $this->adminKey, ['agent_user_id' => $id]);
        $this->assertSame(2, $l['meta']['count'] ?? count($l['data']['policies']));
        [, $all] = $this->call('GET', '/api/list-agent-policies.php', $this->adminKey);
        $this->assertCount(2, $all['data']['policies']);

        $row = (new PDO('sqlite:' . $this->dbPath))->query("SELECT COUNT(*) FROM audit_logs WHERE action = 'agent_policy.set'")->fetchColumn();
        $this->assertSame(3, (int)$row);
    }

    public function testFullManageGrantsAgentWrite(): void
    {
        $wb = $this->workbook();
        [$s, $b] = $this->call('POST', '/api/update-workbook.php', $this->botKey, ['workbook_id' => $wb, 'id' => $wb, 'title' => 'x', 'expected_version' => 1]);
        $this->assertSame(403, $s);
        $this->assertSame('policy.write_denied', $b['error_object']['code']);
        $this->call('POST', '/api/set-agent-policy.php', $this->adminKey, ['agent_user_id' => $this->bot['id'], 'workbook_id' => $wb, 'level' => 'full_manage']);
        [$s2, $b2] = $this->call('POST', '/api/update-workbook.php', $this->botKey, ['workbook_id' => $wb, 'id' => $wb, 'title' => 'x', 'expected_version' => 1]);
        $this->assertSame(200, $s2, json_encode($b2));
        $this->assertTrue($b2['success'] ?? false);
        $this->assertSame('x', $b2['data']['workbook']['title'] ?? null);
        $this->assertSame(2, $b2['data']['workbook']['version'] ?? null);
    }

    public function testAdminOnly(): void
    {
        foreach ([['GET', '/api/get-agent-policy.php'], ['POST', '/api/set-agent-policy.php'], ['GET', '/api/list-agent-policies.php']] as [$m, $p]) {
            [$s] = $this->call($m, $p, null);
            $this->assertSame(401, $s, $p);
            foreach ([$this->memberKey, $this->botKey] as $k) {
                [$s, $b] = $this->call($m, $p, $k, ['agent_user_id' => $this->bot['id'], 'level' => 'full_manage']);
                $this->assertSame(403, $s, $p);
                $this->assertSame('auth.forbidden', $b['error_object']['code']);
            }
        }
        [$s] = $this->call('POST', '/api/get-agent-policy.php', $this->adminKey);
        $this->assertSame(405, $s);
    }

    public function testValidationErrors(): void
    {
        $id = $this->bot['id'];
        $set = fn (array $d) => $this->call('POST', '/api/set-agent-policy.php', $this->adminKey, $d);
        [$s, $b] = $set(['agent_user_id' => $id, 'level' => 'owner']);
        $this->assertSame([400, 'validation.invalid_level'], [$s, $b['error_object']['code']]);
        [$s, $b] = $set(['agent_user_id' => 1, 'level' => 'propose']);
        $this->assertSame([400, 'validation.not_agent'], [$s, $b['error_object']['code']]);
        [$s, $b] = $set(['agent_user_id' => 9999, 'level' => 'propose']);
        $this->assertSame([404, 'user.not_found'], [$s, $b['error_object']['code']]);
        [$s, $b] = $set(['agent_user_id' => $id, 'workbook_id' => 9999, 'level' => 'propose']);
        $this->assertSame([404, 'workbook.not_found'], [$s, $b['error_object']['code']]);
        [$s] = $set(['level' => 'propose']);
        $this->assertSame(400, $s);
        foreach ([0, 1001, 'abc', 1.5] as $bad) {
            [$s, $b] = $set(['agent_user_id' => $id, 'level' => 'propose', 'max_proposals_per_hour' => $bad]);
            $this->assertSame([400, 'validation.invalid_max_proposals_per_hour'], [$s, $b['error_object']['code']], (string)$bad);
        }
        [$s, $b] = $set(['agent_user_id' => $id, 'level' => 'propose', 'allow_public_share' => 'maybe']);
        $this->assertSame('validation.invalid_allow_public_share', $b['error_object']['code']);

        $get = fn (array $q) => $this->call('GET', '/api/get-agent-policy.php', $this->adminKey, $q);
        $this->assertSame(404, $get(['agent_user_id' => 9999])[0]);
        $this->assertSame('validation.not_agent', $get(['agent_user_id' => 1])[1]['error_object']['code']);
        $this->assertSame('workbook.not_found', $get(['agent_user_id' => $id, 'workbook_id' => 9999])[1]['error_object']['code']);
        $this->assertNull($get(['agent_user_id' => $id, 'workbook_id' => $this->workbook()])[1]['data']['policy']);
    }
}
