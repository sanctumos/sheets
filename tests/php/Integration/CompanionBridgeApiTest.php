<?php
declare(strict_types=1);

namespace SanctumSheets\Tests\Integration;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use PDO;
use SanctumSheets\Tests\TestCase;
use Symfony\Component\Process\Process;

/** P5-4: HTTP roundtrip of /companion-bridge/api/v1/*.php and the companion pages over php -S (stopped in tearDown). */
final class CompanionBridgeApiTest extends TestCase
{
    private const POLL = 'poll-key-for-tests';
    private const KEYS = ['page', 'workbook_id', 'workbook_version', 'table_id', 'row_id', 'column_id', 'filter_active', 'focused_proposal_id'];
    private const SECRET = 'CONFIDENTIAL CELL 5521';

    private ?Process $server = null;
    private string $base = '';
    private string $dbPath = '';
    private PDO $db;
    private array $admin;
    /** @var array{workbook:array,table:array,column:array,row:array} */
    private array $wb;
    private string $stdKey = '';

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../../public/includes/workbooks.php';
        require_once __DIR__ . '/../../../public/includes/tables.php';
        $this->dbPath = $this->tmpDir . '/api.db';
        $this->db = sheetsOpenDb($this->dbPath);
        $this->admin = sheetsCreateUser(['username' => 'admin', 'email' => 'admin@example.com', 'password' => 'password-123', 'role' => 'admin'], $this->db);
        sheetsCreateUser(['username' => 'alice', 'email' => 'alice@example.com', 'password' => 'password-123'], $this->db);
        sheetsCreateUser(['username' => 'robot', 'email' => 'robot@example.com', 'account_type' => 'agent'], $this->db);
        $this->wb = sheetsCreateWorkbookForUi($this->admin['id'], 'Admin plan', $this->db);
        sheetsUpdateRow($this->wb['row']['id'], ['expected_version' => 1, 'cells' => [$this->wb['column']['id'] => self::SECRET]], $this->admin['id'], $this->db);
        $this->stdKey = sheetsCreateApiKey($this->admin['id'], 'admin', [], 'standard', $this->db)['api_key'];
        $this->boot(['SHEETS_COMPANION_ENABLED' => '1', 'SHEETS_COMPANION_POLL_KEY' => self::POLL, 'SHEETS_COMPANION_NAME' => 'Zephyr']);
    }

    protected function tearDown(): void
    {
        if ($this->server !== null) {
            $this->server->stop(2, SIGKILL);
            $this->server = null;
        }
        foreach (['', '-wal', '-shm'] as $sfx) {
            @unlink($this->tmpDir . '/companion_bridge.db' . $sfx);
            @unlink($this->dbPath . $sfx);
        }
        parent::tearDown();
    }

    private function boot(array $env): void
    {
        if ($this->server !== null) {
            $this->server->stop(2, SIGKILL);
        }
        [$this->server, $this->base] = $this->startPublicPhpServer($env + [
            'SHEETS_DB_PATH' => $this->dbPath,
            'SHEETS_COMPANION_DB_PATH' => $this->tmpDir . '/companion_bridge.db',
        ]);
    }

    private function client(?CookieJar $jar = null): Client
    {
        return new Client(['base_uri' => $this->base, 'http_errors' => false, 'timeout' => 10, 'allow_redirects' => false, 'cookies' => $jar ?? false]);
    }

    /** @return array{0:Client,1:string} cookie client + CSRF token */
    private function login(string $user, string $pass = 'password-123'): array
    {
        $c = $this->client(new CookieJar());
        $r = $c->post('/api/session-login.php', ['json' => ['username' => $user, 'password' => $pass]]);
        $this->assertSame(200, $r->getStatusCode(), (string)$r->getBody());
        return [$c, json_decode((string)$r->getBody(), true)['data']['csrf_token']];
    }

    /** @return array{0:int,1:array,2:array<string,string>} */
    private function call(Client $c, string $method, string $ep, array $opts = []): array
    {
        $res = $c->request($method, "/companion-bridge/api/v1/$ep.php", $opts);
        return [$res->getStatusCode(), json_decode((string)$res->getBody(), true) ?? [], array_map(fn($v) => $v[0], $res->getHeaders())];
    }

    private function poller(): array
    {
        return ['headers' => ['Authorization' => 'Bearer ' . self::POLL]];
    }

    public function testHealthIsPublicWithSecurityHeaders(): void
    {
        [$s, $b, $h] = $this->call($this->client(), 'GET', 'health');
        $this->assertSame(200, $s);
        $this->assertSame('ok', $b['status']);
        $this->assertTrue($b['enabled']);
        $this->assertSame('nosniff', $h['X-Content-Type-Options'] ?? null);
        $this->assertSame('no-store', $h['Cache-Control'] ?? null);
        $this->assertSame(405, $this->call($this->client(), 'POST', 'health')[0]);
        $this->assertFileExists($this->tmpDir . '/companion_bridge.db', 'the bridge lives in its own SQLite file');
    }

    public function testFullRoundTripWithContextHiddenKeysAndThreadIsolation(): void
    {
        [$admin, $csrf] = $this->login('admin');
        $hdr = ['X-CSRF-Token' => $csrf];

        $this->assertSame(401, $this->call($this->client(), 'GET', 'threads')[0]);
        $this->assertSame(403, $this->call($admin, 'POST', 'threads', ['json' => []])[0], 'missing CSRF');
        $this->assertSame(401, $this->call($admin, 'GET', 'threads', ['headers' => ['Authorization' => 'Bearer nope']])[0], 'bad bearer never falls back to the session');
        $this->assertSame(403, $this->call($this->client(), 'GET', 'threads', ['headers' => ['Authorization' => 'Bearer ' . $this->stdKey]])[0], 'standard key refused');

        [$s, $b] = $this->call($admin, 'POST', 'threads', ['json' => ['title' => 'Plans'], 'headers' => $hdr]);
        $this->assertSame(201, $s);
        $thread = $b['data']['thread']['id'];

        [$s, $b] = $this->call($admin, 'POST', 'messages', ['json' => [
            'thread_id' => $thread, 'body' => 'Fix the totals',
            'context' => ['page' => 'workbook', 'workbook_id' => $this->wb['workbook']['id'], 'workbook_version' => 77,
                'table_id' => $this->wb['table']['id'], 'row_id' => $this->wb['row']['id'], 'column_id' => $this->wb['column']['id'],
                'filter_active' => false, 'cell' => self::SECRET, 'a1' => 'A1'],
        ], 'headers' => $hdr]);
        $this->assertSame(201, $s);
        $msgId = $b['data']['message']['id'];
        $this->assertSame('Admin plan', $b['data']['message']['workbook']['title']);

        $this->assertSame(413, $this->call($admin, 'POST', 'messages', ['json' => ['body' => str_repeat('a', 16385)], 'headers' => $hdr])[0]);
        $this->assertSame(400, $this->call($admin, 'POST', 'messages', ['json' => ['body' => ' '], 'headers' => $hdr])[0]);
        $this->assertSame(400, $this->call($admin, 'GET', 'messages')[0], 'thread_id required');

        // Poller: the §2.3 context only (ids), plus a per-user hidden key; humans cannot poll.
        $this->assertSame(401, $this->call($this->client(), 'GET', 'poll')[0]);
        $this->assertSame(401, $this->call($this->client(), 'GET', 'poll', ['headers' => ['Authorization' => 'Bearer wrong']])[0]);
        $this->assertSame(401, $this->call($admin, 'GET', 'poll')[0], 'a session is not a poll credential');
        [$s, $b] = $this->call($this->client(), 'GET', 'poll', $this->poller() + ['query' => ['since_id' => 0, 'limit' => 10]]);
        $this->assertSame(200, $s);
        $item = $b['data']['messages'][0];
        $this->assertSame($msgId, $item['message_id']);
        $this->assertSame(self::KEYS, array_keys($item['context']));
        $this->assertSame($this->wb['workbook']['id'], $item['context']['workbook_id']);
        $this->assertSame((int)sheetsGetWorkbook($this->wb['workbook']['id'], false, $this->db)['version'], $item['context']['workbook_version']);
        $this->assertStringNotContainsString(self::SECRET, (string)json_encode($b), 'cell content never rides in the handoff');
        $this->assertStringNotContainsString('"A1"', (string)json_encode($b));
        $userToken = $item['api_key'];
        $this->assertMatchesRegularExpression('/^sht_[0-9a-f]{48}$/', $userToken);

        // The hidden key never shows in the user's key list; it works as that user's companion token on the bridge only.
        $list = (string)$this->client()->get('/api/list-api-keys.php', ['headers' => ['X-API-Key' => $this->stdKey]])->getBody();
        $this->assertStringNotContainsString($userToken, $list);
        $this->assertStringNotContainsString('companion_bridge', $list);
        $this->assertStringNotContainsString(' bridge', $list);
        [$s, $b] = $this->call($this->client(), 'GET', 'threads', ['headers' => ['Authorization' => 'Bearer ' . $userToken]]);
        $this->assertSame(200, $s);
        $this->assertSame([$thread], array_column($b['data']['threads'], 'id'));
        $this->assertSame(403, $this->call($this->client(), 'GET', 'poll', ['headers' => ['Authorization' => 'Bearer ' . $userToken]])[0], 'user token cannot poll');
        $res = $this->client()->get('/api/get-workbook.php', ['query' => ['id' => $this->wb['workbook']['id']], 'headers' => ['X-API-Key' => $userToken]]);
        $this->assertSame(403, $res->getStatusCode(), 'a human bridge token never works on /api/* (the companion writes as its own agent)');

        // Ack then no redelivery.
        $this->assertSame(401, $this->call($this->client(), 'POST', 'ack', ['json' => ['ids' => [$msgId]]])[0]);
        $this->assertSame(400, $this->call($this->client(), 'POST', 'ack', ['json' => ['ids' => []]] + $this->poller())[0]);
        [$s, $b] = $this->call($this->client(), 'POST', 'ack', ['json' => ['ids' => [$msgId]]] + $this->poller());
        $this->assertSame([200, 1], [$s, $b['data']['acked']]);
        $this->assertSame([], $this->call($this->client(), 'GET', 'poll', $this->poller())[1]['data']['messages']);

        // Reply (with the proposal the companion filed under its own agent account), then the browser sees it.
        $this->assertSame(401, $this->call($this->client(), 'POST', 'reply', ['json' => ['thread_id' => $thread, 'body' => 'x']])[0]);
        $this->assertSame(404, $this->call($this->client(), 'POST', 'reply', ['json' => ['thread_id' => 'nope', 'body' => 'x']] + $this->poller())[0]);
        $this->assertSame(413, $this->call($this->client(), 'POST', 'reply', ['json' => ['thread_id' => $thread, 'body' => str_repeat('b', 65537)]] + $this->poller())[0]);
        [$s, $b] = $this->call($this->client(), 'POST', 'reply', ['json' => [
            'thread_id' => $thread, 'body' => '**Done**', 'in_reply_to_id' => $msgId, 'metadata' => ['proposal_id' => 9],
        ]] + $this->poller());
        $this->assertSame(201, $s);
        $this->assertSame('out', $b['data']['message']['direction']);
        [$s, $b] = $this->call($admin, 'GET', 'messages', ['query' => ['thread_id' => $thread, 'after_id' => $msgId]]);
        $this->assertSame(200, $s);
        $this->assertSame(['**Done**'], array_column($b['data']['messages'], 'body'));
        $this->assertSame(['id' => 9], $b['data']['messages'][0]['proposal']);
        $all = $this->call($admin, 'GET', 'messages', ['query' => ['thread_id' => $thread]])[1]['data']['messages'];
        $this->assertSame('replied', $all[0]['status']);
        $this->assertStringNotContainsString($userToken, (string)json_encode($all), 'browser projections carry no key');

        // Another user cannot read or write admin's thread.
        [$alice, $aCsrf] = $this->login('alice');
        $this->assertSame(404, $this->call($alice, 'GET', 'messages', ['query' => ['thread_id' => $thread]])[0]);
        $this->assertSame(404, $this->call($alice, 'POST', 'messages', ['json' => ['thread_id' => $thread, 'body' => 'hi'], 'headers' => ['X-CSRF-Token' => $aCsrf]])[0]);
        $this->assertSame([], $this->call($alice, 'GET', 'threads')[1]['data']['threads']);

        // Methods.
        $this->assertSame(405, $this->call($admin, 'DELETE', 'threads', ['headers' => $hdr])[0]);
        $this->assertSame(405, $this->call($this->client(), 'POST', 'poll', $this->poller())[0]);
        $this->assertSame(405, $this->call($this->client(), 'GET', 'ack', $this->poller())[0]);
        $this->assertSame(405, $this->call($this->client(), 'GET', 'reply', $this->poller())[0]);
    }

    public function testUserMessagesAreRateLimited(): void
    {
        [$admin, $csrf] = $this->login('admin');
        for ($i = 0; $i < 30; $i++) {
            $this->assertSame(201, $this->call($admin, 'POST', 'messages', ['json' => ['body' => "m$i"], 'headers' => ['X-CSRF-Token' => $csrf]])[0]);
        }
        [$s, $b] = $this->call($admin, 'POST', 'messages', ['json' => ['body' => 'too many'], 'headers' => ['X-CSRF-Token' => $csrf]]);
        $this->assertSame(429, $s);
        $this->assertSame('companion.rate_limited', $b['error_object']['code']);
    }

    public function testBrowserNeverReceivesKeyPlaintext(): void
    {
        [$admin, $csrf] = $this->login('admin');
        $this->call($admin, 'POST', 'messages', ['json' => ['body' => 'hi'], 'headers' => ['X-CSRF-Token' => $csrf]]);
        $token = $this->call($this->client(), 'GET', 'poll', $this->poller())[1]['data']['messages'][0]['api_key'];
        foreach (['/admin/companion.php', '/admin/index.php', '/admin/settings.php', '/admin/workbook.php?id=' . $this->wb['workbook']['id']] as $path) {
            $body = (string)$admin->get($path)->getBody();
            $this->assertStringNotContainsString($token, $body, $path);
            $this->assertStringNotContainsString(self::POLL, $body, $path);
        }
        $me = (string)$admin->get('/api/session-me.php')->getBody();
        $this->assertStringNotContainsString($token, $me);
        $keys = (string)$admin->get('/api/list-api-keys.php', ['headers' => ['X-API-Key' => $this->stdKey]])->getBody();
        $this->assertStringNotContainsString($token, $keys);
    }

    public function testCompanionPageDrawerBubbleAndAssets(): void
    {
        $this->assertSame('/admin/login.php', parse_url($this->client()->get('/admin/companion.php')->getHeaderLine('Location'), PHP_URL_PATH));

        [$admin] = $this->login('admin');
        $res = $admin->get('/admin/companion.php');
        $html = (string)$res->getBody();
        $this->assertSame(200, $res->getStatusCode());
        $this->assertStringContainsString('<title>Ask Zephyr · Sheets</title>', $html);
        $this->assertStringContainsString('data-companion-mode="page" data-companion-name="Zephyr"', $html);
        $this->assertStringNotContainsString('sheet-companion-bubble', $html);
        $this->assertStringNotContainsString('id="sheet-bottom-bar"', $html);

        foreach (['/admin/index.php', '/admin/proposals.php', '/admin/agents.php', '/admin/settings.php'] as $path) {
            $page = (string)$admin->get($path)->getBody();
            $this->assertStringContainsString('class="sheet-companion-bubble" aria-label="Ask Zephyr"', $page, $path);
            $this->assertStringContainsString('data-companion-mount data-companion-mode="drawer"', $page, $path);
            $this->assertStringContainsString('<script type="module" src="/assets/js/companion.js', $page, $path);
        }
        $page = (string)$admin->get('/admin/workbook.php?id=' . $this->wb['workbook']['id'])->getBody();
        $this->assertStringNotContainsString('sheet-companion-bubble', $page);
        $this->assertMatchesRegularExpression('#data-tab="companion"[^>]*>Zephyr</button>#', $page);

        foreach (['/assets/js/companion.js', '/assets/vendor/sanctum-companion-shell/css/companion.css',
                     '/assets/vendor/sanctum-companion-shell/js/chat/message-view.js', '/assets/vendor/sanctum-companion-shell/js/chat/markdown.js'] as $path) {
            $r = $this->client()->get($path);
            $this->assertSame(200, $r->getStatusCode(), $path);
            $this->assertDoesNotMatchRegularExpression('#(fetch|import)\s*\(?\s*[\'"]https?://#', (string)$r->getBody(), "$path: same-origin only");
        }
    }

    public function testDisabledCompanionIsANoOpAndEndpointsFailClosed(): void
    {
        $this->boot(['SHEETS_COMPANION_POLL_KEY' => self::POLL]);
        [$admin, $csrf] = $this->login('admin');
        $this->assertSame(503, $this->call($admin, 'GET', 'threads')[0]);
        $this->assertSame(503, $this->call($admin, 'POST', 'messages', ['json' => ['body' => 'x'], 'headers' => ['X-CSRF-Token' => $csrf]])[0]);
        $this->assertSame(503, $this->call($this->client(), 'GET', 'poll', $this->poller())[0]);
        $this->assertSame(503, $this->call($this->client(), 'POST', 'ack', ['json' => ['ids' => [1]]] + $this->poller())[0]);
        $this->assertSame(503, $this->call($this->client(), 'POST', 'reply', ['json' => ['thread_id' => 'x', 'body' => 'x']] + $this->poller())[0]);
        $this->assertFalse($this->call($this->client(), 'GET', 'health')[1]['enabled']);

        $this->assertSame(404, $admin->get('/admin/companion.php')->getStatusCode());
        foreach (['/admin/index.php', '/admin/settings.php'] as $path) {
            $page = (string)$admin->get($path)->getBody();
            $this->assertStringNotContainsString('sheet-companion-bubble', $page);
            $this->assertStringNotContainsString('companion.js', $page);
            $this->assertStringNotContainsString('data-companion-mount', $page);
            $this->assertStringNotContainsString('Ask Companion', $page);
        }
        $page = (string)$admin->get('/admin/workbook.php?id=' . $this->wb['workbook']['id'])->getBody();
        $this->assertMatchesRegularExpression('#data-tab="companion"[^>]*aria-disabled="true">Companion is off</button>#', $page);
    }

    public function testWithoutPollKeyThePollPathStaysClosed(): void
    {
        $this->boot(['SHEETS_COMPANION_ENABLED' => '1']);
        $this->assertSame(401, $this->call($this->client(), 'GET', 'poll', $this->poller())[0]);
        $this->assertSame(401, $this->call($this->client(), 'POST', 'ack', ['json' => ['ids' => [1]]] + $this->poller())[0]);
        $this->assertSame(401, $this->call($this->client(), 'POST', 'reply', ['json' => ['thread_id' => 'x', 'body' => 'x']] + $this->poller())[0]);
    }
}
