<?php
declare(strict_types=1);

namespace SanctumSheets\Tests\Integration;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use Psr\Http\Message\ResponseInterface;
use SanctumSheets\Tests\TestCase;
use Symfony\Component\Process\Process;

final class FormulaApiTest extends TestCase
{
    private ?Process $server = null;
    private string $base = '';
    private string $adminPw = 'admin-pass-123';
    private string $adminKey = '';
    private int $wbId = 0;
    private int $tid = 0;
    /** @var array<string,array> slug => column */
    private array $cols = [];
    private int $version = 1;

    protected function setUp(): void
    {
        parent::setUp();
        $dbPath = $this->tmpDir . '/api.db';
        [$code] = $this->runCli(
            ['--username=admin', '--email=admin@example.com', '--password=' . $this->adminPw],
            ['SHEETS_DB_PATH' => $dbPath]
        );
        $this->assertSame(0, $code);
        [$this->server, $this->base] = $this->startPublicPhpServer(['SHEETS_DB_PATH' => $dbPath]);
        $c = $this->client(new CookieJar());
        $res = $c->post('/api/session-login.php', ['json' => ['username' => 'admin', 'password' => $this->adminPw]]);
        $csrf = $this->j($res)['data']['csrf_token'];
        $res = $c->post('/api/create-api-key.php', ['json' => ['name' => 'admin-key'], 'headers' => ['X-CSRF-Token' => $csrf]]);
        $this->assertSame(201, $res->getStatusCode());
        $this->adminKey = $this->j($res)['data']['api_key']['api_key'];

        $this->wbId = $this->ok('create-workbook', ['title' => 'Orders'], 201)['workbook']['id'];
        $this->tid = $this->structural('create-table', ['workbook_id' => $this->wbId, 'name' => 'Lines'], 201)['table']['id'];
        foreach ([
            ['name' => 'Item'],
            ['name' => 'Price', 'col_type' => 'number'],
            ['name' => 'Qty', 'col_type' => 'number'],
            ['name' => 'Shipped', 'col_type' => 'checkbox', 'footer' => 'count'],
            ['name' => 'Status', 'col_type' => 'single_select', 'options' => [['label' => 'Open', 'slot' => 1], ['label' => 'Won', 'slot' => 4]]],
        ] as $def) {
            $col = $this->structural('create-column', $def + ['table_id' => $this->tid], 201)['column'];
            $this->cols[$col['slug']] = $col;
        }
    }

    protected function tearDown(): void
    {
        if ($this->server !== null) {
            $this->server->stop(2, SIGKILL);
            $this->server = null;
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

    private function post(string $api, array $json, ?string $key = null): ResponseInterface
    {
        $headers = $key === '' ? [] : ['X-API-Key' => $key ?? $this->adminKey];
        return $this->client()->post("/api/$api.php", ['json' => $json, 'headers' => $headers]);
    }

    private function ok(string $api, array $json, int $status = 200): array
    {
        $res = $this->post($api, $json);
        $this->assertSame($status, $res->getStatusCode(), "$api: " . $res->getBody());
        return $this->j($res)['data'];
    }

    /** Structural POST carrying the tracked workbook expected_version. */
    private function structural(string $api, array $json, int $status = 200): array
    {
        $data = $this->ok($api, $json + ['expected_version' => $this->version], $status);
        $this->version = $data['workbook']['version'];
        return $data;
    }

    /** GET with a raw query string (so repeated f= stays repeated). */
    private function get(string $api, string $qs, ?string $key = null): ResponseInterface
    {
        $headers = $key === '' ? [] : ['X-API-Key' => $key ?? $this->adminKey];
        return $this->client()->get("/api/$api.php?$qs", ['headers' => $headers]);
    }

    private function id(string $slug): string
    {
        return (string)$this->cols[$slug]['id'];
    }

    public function testFormulaColumnsOverHttp(): void
    {
        // Dry-run validation: stored form + names, or the exact save-time message. Never bumps the version.
        $v = $this->ok('validate-formula', ['table_id' => $this->tid, 'formula' => '= [price] * [QTY]']);
        $this->assertSame(['valid' => true, 'formula' => "= [#{$this->id('price')}] * [#{$this->id('qty')}]", 'display' => '= [Price] * [Qty]',
            'references' => [(int)$this->id('price'), (int)$this->id('qty')]], $v);
        $bad = $this->ok('validate-formula', ['table_id' => $this->tid, 'formula' => '= C7 * [Qty]']);
        $this->assertFalse($bad['valid']);
        $this->assertSame("Cell addresses like C7 can't be used in formulas — use [Column name].", $bad['error']['message']);
        $this->assertSame('Unknown column [Qty2]', $this->ok('validate-formula', ['table_id' => $this->tid, 'formula' => '= [Qty2]'])['error']['message']);
        $this->assertSame(401, $this->post('validate-formula', ['table_id' => $this->tid, 'formula' => '= 1'], '')->getStatusCode());
        $this->assertSame(405, $this->get('validate-formula', "table_id={$this->tid}")->getStatusCode());
        $this->assertSame(404, $this->post('validate-formula', ['table_id' => 424242, 'formula' => '= 1'])->getStatusCode());

        // Rows before the formula exists are evaluated on create-column.
        $a = $this->ok('create-row', ['table_id' => $this->tid, 'cells' => ['item' => 'Desk', 'price' => '120', 'qty' => '2', 'shipped' => true, 'status' => 'Won']], 201)['row'];
        $b = $this->ok('create-row', ['table_id' => $this->tid, 'cells' => ['item' => 'Lamp', 'price' => '30', 'qty' => '0', 'status' => 'Open']], 201)['row'];

        $res = $this->post('create-column', ['table_id' => $this->tid, 'name' => 'Total', 'col_type' => 'number', 'formula' => '= [Price] * [Qty]', 'expected_version' => $this->version]);
        $this->assertSame(201, $res->getStatusCode(), (string)$res->getBody());
        $total = $this->j($res)['data']['column'];
        $this->version = $this->j($res)['data']['workbook']['version'];
        $this->assertSame("= [#{$this->id('price')}] * [#{$this->id('qty')}]", $total['formula']);
        $this->assertNull($total['footer']);
        $tid = (string)$total['id'];
        $per = $this->structural('create-column', ['table_id' => $this->tid, 'name' => 'Per', 'col_type' => 'number', 'formula' => '= [Total] / [Qty]', 'footer' => 'average'], 201)['column'];
        $perId = (string)$per['id'];

        $rows = array_column($this->j($this->get('list-rows', "table_id={$this->tid}"))['data']['rows'], null, 'id');
        $this->assertSame(['240', '120'], [$rows[$a['id']]['cells'][$tid], $rows[$a['id']]['cells'][$perId]]);
        $this->assertSame(['0', ''], [$rows[$b['id']]['cells'][$tid], $rows[$b['id']]['cells'][$perId]], 'divide by zero stores empty');

        // Save-time rejections over HTTP: 400 validation.invalid_formula with the exact message.
        foreach ([
            ['= VLOOKUP([Item], 1)', "VLOOKUP isn't available. Formulas can use SUM, MIN, MAX, AVERAGE, COUNT, ROUND, IF, AND, OR and CONCAT."],
            ['= [Price] * B7', "Cell addresses like C7 can't be used in formulas — use [Column name]."],
            ['= ' . str_repeat('1+', 1000), 'Formulas are limited to 2,000 characters.'],
        ] as [$f, $msg]) {
            $res = $this->post('update-column', ['id' => $total['id'], 'formula' => $f, 'expected_version' => $this->version]);
            $this->assertSame(400, $res->getStatusCode());
            $this->assertSame(['validation.invalid_formula', $msg], [$this->j($res)['error_object']['code'], $this->j($res)['error_object']['message']]);
        }
        $res = $this->post('update-column', ['id' => $this->cols['price']['id'], 'formula' => '= [Total] + 1', 'expected_version' => $this->version]);
        $this->assertSame('Price uses Total, which uses Price.', $this->j($res)['error_object']['message']);
        $res = $this->post('create-column', ['table_id' => $this->tid, 'name' => 'Pick', 'col_type' => 'single_select', 'options' => [['label' => 'A', 'slot' => 1]], 'formula' => '= "A"', 'expected_version' => $this->version]);
        $this->assertSame([400, "Formula columns can't be Select columns."], [$res->getStatusCode(), $this->j($res)['error_object']['message']]);

        // 422 on writes into formula cells (by slug and by id); nothing is written.
        foreach ([['total' => '1'], [$tid => '1'], ['item' => 'Desk 2', 'per' => '']] as $cells) {
            $res = $this->post('update-row', ['id' => $a['id'], 'expected_version' => 1, 'cells' => $cells]);
            $this->assertSame(422, $res->getStatusCode(), (string)$res->getBody());
            $this->assertSame('formula.read_only', $this->j($res)['error_object']['code']);
        }
        $res = $this->post('create-row', ['table_id' => $this->tid, 'cells' => ['total' => '5']]);
        $this->assertSame([422, 'formula.read_only'], [$res->getStatusCode(), $this->j($res)['error_object']['code']]);

        // Recompute on source cell save.
        $saved = $this->ok('update-row', ['id' => $b['id'], 'expected_version' => 1, 'cells' => ['qty' => 3]])['row'];
        $this->assertSame([2, '90', '30'], [$saved['version'], $saved['cells'][$tid], $saved['cells'][$perId]]);
        $hits = $this->j($this->get('search', 'q=240'))['data']['rows'];
        $this->assertSame([$a['id']], array_column($hits, 'row_id'), 'FTS indexes the computed value');

        // Footer: a structural write (stale version is a 409); select options stay the bare list.
        $res = $this->post('update-column', ['id' => $total['id'], 'footer' => 'sum', 'expected_version' => $this->version - 1]);
        $this->assertSame([409, 'workbook.version_conflict'], [$res->getStatusCode(), $this->j($res)['error_object']['code']]);
        $this->assertSame('sum', $this->structural('update-column', ['id' => $total['id'], 'footer' => 'sum'])['column']['footer']);
        $st = $this->structural('update-column', ['id' => $this->cols['status']['id'], 'footer' => 'count'])['column'];
        $this->assertSame([[['label' => 'Open', 'slot' => 1], ['label' => 'Won', 'slot' => 4]], 'count'], [$st['options'], $st['footer']]);
        $res = $this->post('update-column', ['id' => $this->cols['item']['id'], 'footer' => 'sum', 'expected_version' => $this->version]);
        $this->assertSame([400, 'validation.invalid_footer'], [$res->getStatusCode(), $this->j($res)['error_object']['code']]);
        $listed = array_column($this->j($this->get('list-columns', "table_id={$this->tid}"))['data']['columns'], null, 'slug');
        $this->assertSame(['count', 'sum', 'average', null], [$listed['shipped']['footer'], $listed['total']['footer'], $listed['per']['footer'], $listed['item']['footer']]);

        $c = $this->ok('create-row', ['table_id' => $this->tid, 'cells' => ['item' => 'Chair', 'price' => '50', 'qty' => '4', 'shipped' => '1', 'status' => 'Won']], 201)['row'];
        $this->assertSame('200', $c['cells'][$tid]);

        // Footer over every row, then over the filtered rows (same f= as list-rows).
        $all = $this->j($this->get('table-footer', "table_id={$this->tid}"));
        $this->assertSame([3, 3], [$all['meta']['matched'], $all['meta']['total']]);
        $by = array_column($all['data']['footers'], null, 'slug');
        $this->assertSame(['shipped', 'status', 'total', 'per'], array_column($all['data']['footers'], 'slug'));
        $this->assertSame(['530', 2, 3, '66.66666666666667'], [$by['total']['value'], $by['shipped']['value'], $by['status']['value'], $by['per']['value']]);
        $this->assertSame(['sum', 0], [$by['total']['aggregate'], $by['total']['errors']]);

        $won = $this->j($this->get('table-footer', "table_id={$this->tid}&f=status:any:Won&f=price:gt:60"));
        $this->assertSame([1, 3], [$won['meta']['matched'], $won['meta']['total']]);
        $this->assertSame([['column' => 'status', 'op' => 'any', 'value' => ['Won']], ['column' => 'price', 'op' => 'gt', 'value' => '60']], $won['meta']['filters']);
        $by = array_column($won['data']['footers'], null, 'slug');
        $this->assertSame(['240', 1, 1], [$by['total']['value'], $by['shipped']['value'], $by['status']['value']]);
        $shippedWon = array_column($this->j($this->get('table-footer', "table_id={$this->tid}&f=status:any:Won"))['data']['footers'], null, 'slug');
        $this->assertSame(['440', 2], [$shippedWon['total']['value'], $shippedWon['shipped']['value']], 'Checkbox Count counts checked');

        $this->assertSame(400, $this->get('table-footer', "table_id={$this->tid}&f=nope:empty")->getStatusCode());
        $this->assertSame(401, $this->get('table-footer', "table_id={$this->tid}", '')->getStatusCode());
        $this->assertSame(404, $this->get('table-footer', 'table_id=424242')->getStatusCode());
        $this->assertSame(400, $this->get('table-footer', '')->getStatusCode());
        $this->assertSame(405, $this->post('table-footer', ['table_id' => $this->tid])->getStatusCode());

        // Remove formula keeps values and the cells become writable.
        $plain = $this->structural('update-column', ['id' => $total['id'], 'formula' => null])['column'];
        $this->assertNull($plain['formula']);
        $this->assertSame('5', $this->ok('update-row', ['id' => $c['id'], 'expected_version' => 1, 'cells' => ['total' => '5']])['row']['cells'][$tid]);
        $this->assertSame('240', $this->j($this->get('get-row', "id={$a['id']}"))['data']['row']['cells'][$tid]);
    }
}
