<?php
declare(strict_types=1);

namespace SanctumSheets\Tests\Integration;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use PDO;
use Psr\Http\Message\ResponseInterface;
use SanctumSheets\Tests\TestCase;
use Symfony\Component\Process\Process;

final class QuerySearchApiTest extends TestCase
{
    private ?Process $server = null;
    private string $base = '';
    private string $dbPath = '';
    private string $adminPw = 'admin-pass-123';
    private string $adminKey = '';
    private int $wbId = 0;
    private int $tid = 0;
    /** @var array<string,int> */
    private array $rows = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->dbPath = $this->tmpDir . '/api.db';
        [$code] = $this->runCli(
            ['--username=admin', '--email=admin@example.com', '--password=' . $this->adminPw],
            ['SHEETS_DB_PATH' => $this->dbPath]
        );
        $this->assertSame(0, $code);
        [$this->server, $this->base] = $this->startPublicPhpServer(['SHEETS_DB_PATH' => $this->dbPath]);
        $c = $this->client(new CookieJar());
        $res = $c->post('/api/session-login.php', ['json' => ['username' => 'admin', 'password' => $this->adminPw]]);
        $csrf = $this->j($res)['data']['csrf_token'];
        $res = $c->post('/api/create-api-key.php', ['json' => ['name' => 'admin-key'], 'headers' => ['X-CSRF-Token' => $csrf]]);
        $this->assertSame(201, $res->getStatusCode());
        $this->adminKey = $this->j($res)['data']['api_key']['api_key'];

        $this->wbId = $this->ok('create-workbook', ['title' => 'Sales Pipeline'], 201)['workbook']['id'];
        $this->tid = $this->ok('create-table', ['workbook_id' => $this->wbId, 'name' => 'Deals', 'expected_version' => 1], 201)['table']['id'];
        $v = 2;
        foreach ([
            ['name' => 'Name'],
            ['name' => 'Amount', 'col_type' => 'number'],
            ['name' => 'Close', 'col_type' => 'date'],
            ['name' => 'Done', 'col_type' => 'checkbox'],
            ['name' => 'Status', 'col_type' => 'single_select', 'options' => [['label' => 'Won', 'slot' => 4], ['label' => 'Lost', 'slot' => 5], ['label' => 'Lead', 'slot' => 1]]],
        ] as $def) {
            $this->ok('create-column', $def + ['table_id' => $this->tid, 'expected_version' => $v++], 201);
        }
        foreach ([
            'acme' => ['name' => 'Acme', 'amount' => '500', 'close' => '2026-03-01', 'done' => true, 'status' => 'Won'],
            'beta' => ['name' => 'Beta', 'amount' => '20', 'status' => 'Lost'],
            'gamma' => ['name' => 'Gamma', 'close' => '2026-01-15', 'status' => 'Lead'],
            'delta' => ['name' => 'Delta', 'amount' => '900', 'close' => '2026-02-01', 'status' => 'Won'],
        ] as $k => $cells) {
            $this->rows[$k] = $this->ok('create-row', ['table_id' => $this->tid, 'cells' => $cells], 201)['row']['id'];
        }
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

    private function client(?CookieJar $jar = null): Client
    {
        return new Client(['base_uri' => $this->base, 'http_errors' => false, 'timeout' => 15, 'cookies' => $jar ?? false]);
    }

    private function j(ResponseInterface $res): array
    {
        $d = json_decode((string)$res->getBody(), true);
        $this->assertIsArray($d, 'non-JSON body: ' . $res->getBody());
        return $d;
    }

    private function ok(string $api, array $json, int $status = 200): array
    {
        $res = $this->client()->post("/api/$api.php", ['json' => $json, 'headers' => ['X-API-Key' => $this->adminKey]]);
        $this->assertSame($status, $res->getStatusCode(), "$api: " . $res->getBody());
        return $this->j($res)['data'];
    }

    /** GET with a raw query string (so repeated f= stays repeated). */
    private function get(string $api, string $qs, ?string $key = null): ResponseInterface
    {
        $headers = $key === '' ? [] : ['X-API-Key' => $key ?? $this->adminKey];
        return $this->client()->get("/api/$api.php?$qs", ['headers' => $headers]);
    }

    /** @return array{0:list<string>,1:array} row keys + meta */
    private function list(string $qs): array
    {
        $res = $this->get('list-rows', "table_id={$this->tid}&$qs");
        $this->assertSame(200, $res->getStatusCode(), (string)$res->getBody());
        $body = $this->j($res);
        $flip = array_flip($this->rows);
        return [array_map(static fn(array $r): string => $flip[$r['id']] ?? (string)$r['id'], $body['data']['rows']), $body['meta']];
    }

    private function wbVersion(): int
    {
        $db = new PDO('sqlite:' . $this->dbPath);
        return (int)$db->query('SELECT version FROM workbooks WHERE id = ' . $this->wbId)->fetchColumn();
    }

    public function testListRowsFilterSortOverHttp(): void
    {
        $version = $this->wbVersion();
        [$keys, $meta] = $this->list('');
        $this->assertSame(['acme', 'beta', 'gamma', 'delta'], $keys, 'stored order without a sort');
        $this->assertSame(['count' => 4, 'total' => 4, 'matched' => 4, 'limit' => 200, 'offset' => 0, 'sort' => null, 'filters' => []], $meta);

        // VISUAL-SPEC example shape: sort=-close&f=status:any:Won,Lost
        [$keys, $meta] = $this->list('sort=-close&f=status:any:Won,Lost');
        $this->assertSame(['acme', 'delta', 'beta'], $keys, 'beta has no close date: last');
        $this->assertSame([3, 4, 3], [$meta['count'], $meta['total'], $meta['matched']]);
        $this->assertSame(['column' => 'close', 'direction' => 'desc'], $meta['sort']);

        [$keys, $meta] = $this->list('f=status:any:Won,Lost&f=amount:gt:100&sort=amount');
        $this->assertSame(['acme', 'delta'], $keys, 'two columns ANDed');
        [$keys] = $this->list('f%5B%5D=done%3Achecked');
        $this->assertSame(['acme'], $keys, 'f[]= encoded form');
        [$keys] = $this->list('f=done:unchecked&f=name:contains:A&limit=1&offset=1');
        $this->assertSame(['gamma'], $keys);
        [$keys, $meta] = $this->list('f=close:between:2026-01-01,2026-02-28');
        $this->assertSame([['gamma', 'delta'], 2], [$keys, $meta['matched']]);
        [$keys] = $this->list('f=amount:empty');
        $this->assertSame(['gamma'], $keys);

        foreach (['sort=nope' => 'validation.invalid_sort', 'sort=amount,name' => 'validation.invalid_sort',
                  'f=nope:contains:x' => 'validation.invalid_filter', 'f=amount:contains:5' => 'validation.invalid_filter',
                  'f=done:checked&f=done:unchecked' => 'validation.invalid_filter'] as $qs => $code) {
            $res = $this->get('list-rows', "table_id={$this->tid}&$qs");
            $this->assertSame(400, $res->getStatusCode(), $qs);
            $this->assertSame($code, $this->j($res)['error_object']['code'], $qs);
        }
        $this->assertSame($version, $this->wbVersion(), 'personal view never persisted / versioned');
        $res = $this->get('list-rows', 'table_id=999999&sort=name');
        $this->assertSame([404, 'table.not_found'], [$res->getStatusCode(), $this->j($res)['error_object']['code']]);
    }

    public function testWindowDefaultAppliedAfterFilter(): void
    {
        $db = new PDO('sqlite:' . $this->dbPath);
        $db->exec('BEGIN');
        $ins = $db->prepare("INSERT INTO sheet_rows (table_id, sort_order, version, created_at, updated_at) VALUES (:t, :s, 1, '2026-01-01T00:00:00Z', '2026-01-01T00:00:00Z')");
        $cell = $db->prepare("INSERT INTO sheet_cells (row_id, column_id, value_text, created_at, updated_at)
            SELECT :r, id, CASE slug WHEN 'name' THEN :n ELSE '' END, '2026-01-01T00:00:00Z', '2026-01-01T00:00:00Z' FROM sheet_columns WHERE table_id = :t");
        for ($i = 0; $i < 300; $i++) {
            $ins->execute([':t' => $this->tid, ':s' => 100 + $i]);
            $cell->execute([':r' => (int)$db->lastInsertId(), ':n' => $i % 4 ? "keep $i" : "skip $i", ':t' => $this->tid]);
        }
        $db->exec('COMMIT');
        [, $meta] = $this->list('f=name:contains:keep');
        $this->assertSame([200, 304, 225, 200], [$meta['count'], $meta['total'], $meta['matched'], $meta['limit']]);
        [, $meta] = $this->list('f=name:contains:keep&offset=200');
        $this->assertSame([25, 225], [$meta['count'], $meta['matched']]);
        [, $meta] = $this->list('');
        $this->assertSame([200, 304, 304], [$meta['count'], $meta['total'], $meta['matched']]);
    }

    public function testSearchOverHttp(): void
    {
        // A cell save is findable through the API.
        $row = $this->ok('update-row', ['id' => $this->rows['beta'], 'expected_version' => 1, 'cells' => ['name' => 'Beta Zanzibar <b>']]);
        $this->assertSame(2, $row['row']['version']);
        $res = $this->get('search', 'q=zanzibar');
        $this->assertSame(200, $res->getStatusCode(), (string)$res->getBody());
        $body = $this->j($res);
        $this->assertTrue($body['success']);
        $hit = $body['data']['rows'][0];
        $this->assertSame([$this->wbId, $this->tid, $this->rows['beta'], 'Sales Pipeline', 'Deals', 'Beta Zanzibar <b>'],
            [$hit['workbook_id'], $hit['table_id'], $hit['row_id'], $hit['workbook_title'], $hit['table_name'], $hit['first_column_value']]);
        $this->assertSame('Name: Beta <mark>Zanzibar</mark> &lt;b&gt;', $hit['snippet']);
        $this->assertSame(['query' => 'zanzibar', 'workbook_id' => null, 'count' => 1, 'total_workbooks' => 0, 'total_rows' => 1, 'limit' => 20, 'offset' => 0], $body['meta']);

        $wb = $this->j($this->get('search', 'q=sales'))['data']['workbooks'];
        $this->assertSame([$this->wbId, '<mark>Sales</mark> Pipeline', 1], [$wb[0]['workbook_id'], $wb[0]['title_html'], $wb[0]['table_count']]);

        // Scope, trash, errors.
        $other = $this->ok('create-workbook', ['title' => 'Zanzibar Imports'], 201)['workbook'];
        $all = $this->j($this->get('search', 'q=zanzibar'));
        $this->assertSame([1, 1], [$all['meta']['total_workbooks'], $all['meta']['total_rows']]);
        $scoped = $this->j($this->get('search', "q=zanzibar&workbook_id={$this->wbId}"));
        $this->assertSame([0, 1, $this->wbId], [$scoped['meta']['total_workbooks'], $scoped['meta']['total_rows'], $scoped['meta']['workbook_id']]);
        $this->ok('delete-workbook', ['id' => $other['id']]);
        $this->assertSame(0, $this->j($this->get('search', 'q=zanzibar'))['meta']['total_workbooks'], 'trashed workbook absent');
        $res = $this->get('search', "q=zanzibar&workbook_id={$other['id']}");
        $this->assertSame([404, 'workbook.not_found'], [$res->getStatusCode(), $this->j($res)['error_object']['code']]);
        $this->ok('delete-workbook', ['id' => $this->wbId]);
        $this->assertSame([], $this->j($this->get('search', 'q=zanzibar'))['data']['rows'], 'trashed workbook rows absent');

        $res = $this->get('search', 'q=');
        $this->assertSame([400, 'validation.missing_query'], [$res->getStatusCode(), $this->j($res)['error_object']['code']]);
        $res = $this->get('search', 'q[]=x');
        $this->assertSame(400, $res->getStatusCode());
        $res = $this->client()->post('/api/search.php?q=x', ['headers' => ['X-API-Key' => $this->adminKey]]);
        $this->assertSame(405, $res->getStatusCode());
    }

    public function testAuthAndAgentsMayRead(): void
    {
        foreach (['search' => 'q=acme', 'list-rows' => "table_id={$this->tid}&sort=name"] as $api => $qs) {
            $res = $this->get($api, $qs, '');
            $this->assertSame(401, $res->getStatusCode(), $api);
            $this->assertSame('auth.required', $this->j($res)['error_object']['code']);
        }
        $res = $this->client()->post('/api/create-user.php', ['json' => ['username' => 'bot', 'email' => 'bot@example.com', 'account_type' => 'agent'],
            'headers' => ['X-API-Key' => $this->adminKey]]);
        $agentId = $this->j($res)['data']['user']['id'];
        $key = $this->ok('create-api-key', ['name' => 'bot-key', 'user_id' => $agentId], 201)['api_key']['api_key'];
        $db = new PDO('sqlite:' . $this->dbPath);
        foreach (['read_only', 'propose', 'full_manage'] as $level) {
            $db->prepare('UPDATE agent_policies SET level = :l WHERE agent_user_id = :u')->execute([':l' => $level, ':u' => $agentId]);
            $res = $this->get('search', 'q=acme', $key);
            $this->assertSame(200, $res->getStatusCode(), "$level: " . $res->getBody());
            $this->assertSame(1, $this->j($res)['meta']['total_rows']);
            $this->assertSame(200, $this->get('list-rows', "table_id={$this->tid}&f=status:any:Won", $key)->getStatusCode());
        }
    }
}
