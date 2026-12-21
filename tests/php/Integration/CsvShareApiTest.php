<?php
declare(strict_types=1);

namespace SanctumSheets\Tests\Integration;

use GuzzleHttp\Client;
use PDO;
use Psr\Http\Message\ResponseInterface;
use SanctumSheets\Tests\TestCase;
use Symfony\Component\Process\Process;

final class CsvShareApiTest extends TestCase
{
    private ?Process $server = null;
    private string $base = '';
    private string $dbPath = '';
    private string $adminKey = '';
    private string $botKey = '';
    private array $bot = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->dbPath = $this->tmpDir . '/api.db';
        [$code] = $this->runCli(['--username=admin', '--email=admin@example.com', '--password=admin-pass-123'], ['SHEETS_DB_PATH' => $this->dbPath]);
        $this->assertSame(0, $code);
        [$this->server, $this->base] = $this->startPublicPhpServer([
            'SHEETS_DB_PATH' => $this->dbPath, 'SHEETS_RATE_LIMIT_EXPORT' => '6', 'SHEETS_RATE_LIMIT_SHARE' => '5',
        ]);
        $jar = new \GuzzleHttp\Cookie\CookieJar();
        $c = $this->client($jar);
        $login = $this->j($c->post('/api/session-login.php', ['json' => ['username' => 'admin', 'password' => 'admin-pass-123']]));
        $res = $c->post('/api/create-api-key.php', ['json' => ['name' => 'k'], 'headers' => ['X-CSRF-Token' => $login['data']['csrf_token']]]);
        $this->adminKey = $this->j($res)['data']['api_key']['api_key'];
        [$s, $b] = $this->call('POST', '/api/create-user.php', $this->adminKey, ['username' => 'scout', 'email' => 'scout@example.com', 'account_type' => 'agent']);
        $this->assertSame(201, $s, json_encode($b));
        $this->bot = $b['data']['user'];
        [, $b] = $this->call('POST', '/api/create-api-key.php', $this->adminKey, ['name' => 'u', 'user_id' => $this->bot['id']]);
        $this->botKey = $b['data']['api_key']['api_key'];
    }

    protected function tearDown(): void
    {
        if ($this->server !== null) {
            $this->server->stop(2, SIGKILL);
            $this->server = null;
        }
        parent::tearDown();
    }

    private function client(\GuzzleHttp\Cookie\CookieJar|false $jar = false): Client
    {
        return new Client(['base_uri' => $this->base, 'http_errors' => false, 'timeout' => 30, 'cookies' => $jar]);
    }

    private function j(ResponseInterface $res): array
    {
        $d = json_decode((string)$res->getBody(), true);
        $this->assertIsArray($d, (string)$res->getBody());
        return $d;
    }

    /** @return array{0:int,1:array} */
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

    private function raw(string $pathAndQuery, ?string $key): ResponseInterface
    {
        return $this->client()->get($pathAndQuery, ['headers' => $key === null ? [] : ['X-API-Key' => $key]]);
    }

    private function sql(string $q): mixed
    {
        return (new PDO('sqlite:' . $this->dbPath))->query($q)->fetchColumn();
    }

    private function policy(string $level, ?bool $share = null): void
    {
        $in = ['agent_user_id' => $this->bot['id'], 'level' => $level];
        if ($share !== null) {
            $in['allow_public_share'] = $share;
        }
        [$s, $b] = $this->call('POST', '/api/set-agent-policy.php', $this->adminKey, $in);
        $this->assertSame(200, $s, json_encode($b));
    }

    private const DEALS = "Name,Amount,Stage,Done\r\nAcme,1200.5,Won,yes\r\n=HYPERLINK(\"x\"),-3,Lead,no\r\nBeta,40,Won,x\r\n";

    public function testPreviewImportExportOverHttp(): void
    {
        // Preview: detection + no write.
        $revs = (int)$this->sql('SELECT COUNT(*) FROM sheet_revisions');
        [$s, $b] = $this->call('POST', '/api/preview-csv.php', $this->adminKey, ['csv' => self::DEALS, 'filename' => 'deals.csv']);
        $this->assertSame(200, $s, json_encode($b));
        $p = $b['data']['preview'];
        $this->assertSame(['text', 'number', 'single_select', 'checkbox'], array_column($p['columns'], 'type'));
        $this->assertSame(3, $p['row_count']);
        $this->assertSame($revs, (int)$this->sql('SELECT COUNT(*) FROM sheet_revisions'));
        [$s, $b] = $this->call('POST', '/api/preview-csv.php', $this->adminKey, ['csv' => "a,b\n1,\"open\n"]);
        $this->assertSame(400, $s);
        $this->assertSame('csv.unclosed_quote', $b['error_object']['code']);
        $this->assertSame(['line' => 2], $b['error_object']['details']);
        [$s, $b] = $this->call('POST', '/api/preview-csv.php', $this->adminKey, ['csv' => "a\n" . str_repeat("1\n", 10001)]);
        $this->assertSame(413, $s);
        $this->assertSame(10001, $b['error_object']['details']['row_count']);

        // Import a new workbook (JSON body).
        [$s, $b] = $this->call('POST', '/api/import-csv.php', $this->adminKey, ['mode' => 'workbook', 'title' => 'Deals', 'csv' => self::DEALS, 'filename' => 'deals.csv']);
        $this->assertSame(201, $s, json_encode($b));
        $out = $b['data'];
        $this->assertSame(3, $out['imported_rows']);
        $tid = $out['table']['id'];
        $wbId = $out['workbook']['id'];
        $this->assertSame('workbook.import_csv', $this->sql("SELECT action FROM audit_logs WHERE action LIKE '%import%'"));

        // Append via multipart with a Windows-1252 file; stale version is a 409 with current_version.
        [$s, $b] = $this->call('POST', '/api/import-csv.php', $this->adminKey, ['mode' => 'append', 'table_id' => $tid, 'expected_version' => 1, 'csv' => "Name\nx\n"]);
        $this->assertSame(409, $s);
        $this->assertSame(2, $b['current_version']);
        $res = $this->client()->post('/api/import-csv.php', [
            'headers' => ['X-API-Key' => $this->adminKey],
            'multipart' => [
                ['name' => 'mode', 'contents' => 'append'],
                ['name' => 'table_id', 'contents' => (string)$tid],
                ['name' => 'expected_version', 'contents' => '2'],
                ['name' => 'file', 'contents' => "Name,Amount,Ghost\nCaf\xE9,7,boo\n", 'filename' => 'more.csv'],
            ],
        ]);
        $b = $this->j($res);
        $this->assertSame(200, $res->getStatusCode(), json_encode($b));
        $this->assertSame(1, $b['data']['imported_rows']);
        $this->assertSame(['Ghost'], $b['data']['skipped_headers']);
        $this->assertSame('Before import of more.csv', $this->sql("SELECT change_summary FROM sheet_revisions WHERE workbook_id = $wbId ORDER BY version DESC LIMIT 1"));

        // Export all.
        $res = $this->raw("/api/export-csv.php?table_id=$tid", $this->adminKey);
        $this->assertSame(200, $res->getStatusCode(), (string)$res->getBody());
        $this->assertSame('text/csv; charset=utf-8', $res->getHeaderLine('Content-Type'));
        $this->assertSame('attachment; filename="deals-deals.csv"', $res->getHeaderLine('Content-Disposition'));
        $this->assertSame("\xEF\xBB\xBFName,Amount,Stage,Done\r\nAcme,1200.5,Won,TRUE\r\n\"'=HYPERLINK(\"\"x\"\")\",-3,Lead,FALSE\r\nBeta,40,Won,TRUE\r\nCafé,7,,FALSE\r\n", (string)$res->getBody());

        // Export shown: repeated f=, sort, hide.
        $res = $this->raw("/api/export-csv.php?table_id=$tid&view=shown&f=done:checked&f=amount:gt:0&sort=-amount&hide=stage", $this->adminKey);
        $this->assertSame(200, $res->getStatusCode(), (string)$res->getBody());
        $this->assertSame("\xEF\xBB\xBFName,Amount,Done\r\nAcme,1200.5,TRUE\r\nBeta,40,TRUE\r\n", (string)$res->getBody());
        $res = $this->raw("/api/export-csv.php?table_id=$tid&view=shown&hide=name", $this->adminKey);
        $this->assertSame(400, $res->getStatusCode());
        $this->assertSame('validation.invalid_hide', $this->j($res)['error_object']['code']);

        // Errors stay JSON.
        $res = $this->raw('/api/export-csv.php?table_id=999', $this->adminKey);
        $this->assertSame(404, $res->getStatusCode());
        $this->assertStringContainsString('application/json', $res->getHeaderLine('Content-Type'));
        $this->assertSame(401, $this->raw("/api/export-csv.php?table_id=$tid", null)->getStatusCode());

        // Agents: read_only may export, may not import.
        $this->policy('read_only');
        $this->assertSame(200, $this->raw("/api/export-csv.php?table_id=$tid", $this->botKey)->getStatusCode());
        [$s, $b] = $this->call('POST', '/api/import-csv.php', $this->botKey, ['mode' => 'append', 'table_id' => $tid, 'expected_version' => 3, 'csv' => "Name\nbot\n"]);
        $this->assertSame(403, $s);
        $this->assertSame('policy.write_denied', $b['error_object']['code']);

        // Trashed workbook: export 409.
        [$s] = $this->call('POST', '/api/delete-workbook.php', $this->adminKey, ['id' => $wbId]);
        $this->assertSame(200, $s);
        $res = $this->raw("/api/export-csv.php?table_id=$tid", $this->adminKey);
        $this->assertSame(409, $res->getStatusCode());
        $this->assertSame('workbook.trashed', $this->j($res)['error_object']['code']);
    }

    public function testExportRateLimitTripsAtTheLoweredCap(): void
    {
        [, $b] = $this->call('POST', '/api/import-csv.php', $this->adminKey, ['mode' => 'workbook', 'title' => 'RL', 'csv' => "a\n1\n"]);
        $tid = $b['data']['table']['id'];
        for ($i = 0; $i < 6; $i++) {
            $this->assertSame(200, $this->raw("/api/export-csv.php?table_id=$tid", $this->adminKey)->getStatusCode());
        }
        $res = $this->raw("/api/export-csv.php?table_id=$tid", $this->adminKey);
        $this->assertSame(429, $res->getStatusCode());
        $this->assertGreaterThan(0, (int)$res->getHeaderLine('Retry-After'));
        $this->assertSame('rate_limit.exceeded', $this->j($res)['error_object']['code']);
        $this->assertSame(6, (int)$this->sql("SELECT COUNT(*) FROM rate_limits WHERE bucket_key LIKE 'export:%'"), 'denied hits are not recorded');
        $this->assertSame(200, $this->raw("/api/export-csv.php?table_id=$tid", $this->botKey)->getStatusCode(), 'per user');
    }

    public function testShareCreateRotateGetListRevokeAndAgentGate(): void
    {
        [, $b] = $this->call('POST', '/api/create-workbook.php', $this->adminKey, ['title' => 'Budget']);
        $wb = $b['data']['workbook']['id'];

        [$s, $b] = $this->call('GET', '/api/get-share.php', $this->adminKey, ['workbook_id' => $wb]);
        $this->assertSame(200, $s);
        $this->assertNull($b['data']['share']['share_token']);
        $this->assertNull($b['data']['share']['share_url']);

        [$s, $b] = $this->call('POST', '/api/share-workbook.php', $this->adminKey, ['workbook_id' => $wb, 'expires_in_hours' => 720]);
        $this->assertSame(200, $s, json_encode($b));
        $first = $b['data']['share'];
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $first['share_token']);
        [, $b] = $this->call('POST', '/api/share-workbook.php', $this->adminKey, ['workbook_id' => $wb]);
        $tok = $b['data']['share']['share_token'];
        $this->assertNotSame($first['share_token'], $tok);
        $this->assertTrue($b['data']['share']['rotated']);
        $this->assertNull($b['data']['share']['share_expires_at']);

        [, $b] = $this->call('GET', '/api/get-share.php', $this->adminKey, ['workbook_id' => $wb]);
        $this->assertSame("/share.php?token=$tok", $b['data']['share']['share_url']);
        [, $b] = $this->call('GET', '/api/list-shares.php', $this->adminKey);
        $this->assertSame([$tok], array_column($b['data']['shares'], 'share_token'));
        [, $b] = $this->call('GET', '/api/get-workbook.php', $this->adminKey, ['id' => $wb]);
        $this->assertSame($tok, $b['data']['workbook']['share_token']);
        $this->assertSame(1, $b['data']['workbook']['version'], 'no version bump');
        [, $b] = $this->call('GET', '/api/list-workbooks.php', $this->adminKey);
        $this->assertSame($tok, $b['data']['workbooks'][0]['share_token']);
        $this->assertStringNotContainsString($tok, (string)$this->sql('SELECT group_concat(details_json) FROM audit_logs'));
        $this->assertSame(401, $this->client()->get('/api/get-share.php', ['query' => ['workbook_id' => $wb]])->getStatusCode());

        [$s, $b] = $this->call('POST', '/api/share-workbook.php', $this->adminKey, ['workbook_id' => $wb, 'expires_at' => '2001-01-01T00:00:00Z']);
        $this->assertSame(400, $s);
        $this->assertSame('validation.invalid_expires_at', $b['error_object']['code']);

        // Agent gate.
        [$s, $b] = $this->call('POST', '/api/share-workbook.php', $this->botKey, ['workbook_id' => $wb]);
        $this->assertSame(403, $s);
        $this->assertSame('policy.share_denied', $b['error_object']['code']);
        $this->policy('propose', true);
        [$s, $b] = $this->call('POST', '/api/share-workbook.php', $this->botKey, ['workbook_id' => $wb]);
        $this->assertSame(200, $s, json_encode($b));
        $this->policy('read_only', true);
        [$s, $b] = $this->call('POST', '/api/revoke-share.php', $this->botKey, ['workbook_id' => $wb]);
        $this->assertSame(403, $s);

        [$s, $b] = $this->call('POST', '/api/revoke-share.php', $this->adminKey, ['workbook_id' => $wb]);
        $this->assertSame(200, $s);
        $this->assertTrue($b['data']['revoked']);
        [, $b] = $this->call('POST', '/api/revoke-share.php', $this->adminKey, ['workbook_id' => $wb]);
        $this->assertFalse($b['data']['revoked']);
        [, $b] = $this->call('GET', '/api/list-shares.php', $this->adminKey);
        $this->assertSame([], $b['data']['shares']);

        // Trashed: refused. Share rate limit (cap 5 in this server; every authenticated attempt counts, as in Docs):
        // 3 so far for admin, 2 trashed refusals, then 429.
        [$s] = $this->call('POST', '/api/delete-workbook.php', $this->adminKey, ['id' => $wb]);
        $this->assertSame(200, $s);
        for ($i = 0; $i < 2; $i++) {
            [$s, $b] = $this->call('POST', '/api/share-workbook.php', $this->adminKey, ['workbook_id' => $wb]);
            $this->assertSame(409, $s);
            $this->assertSame('workbook.trashed', $b['error_object']['code']);
        }
        [$s, $b] = $this->call('POST', '/api/share-workbook.php', $this->adminKey, ['workbook_id' => $wb]);
        $this->assertSame(429, $s);
        $this->assertSame('rate_limit.exceeded', $b['error_object']['code']);
        [$s] = $this->call('GET', '/api/share-workbook.php', $this->adminKey, ['workbook_id' => $wb]);
        $this->assertSame(405, $s);
    }
}
