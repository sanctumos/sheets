<?php
declare(strict_types=1);

namespace SanctumSheets\Tests\Integration;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use PDO;
use Psr\Http\Message\ResponseInterface;
use SanctumSheets\Tests\TestCase;
use Symfony\Component\Process\Process;

/**
 * P5-2 grid endpoints over real HTTP: grid-rows (window, row_id=, locate, count_column), batch-update-rows (paste with
 * the B5 cut), delete-rows (dry run + all-or-nothing), end-edit-session (sendBeacon form post with csrf_token), and the
 * browser download /admin/export.php.
 */
final class GridApiHttpTest extends TestCase
{
    private ?Process $server = null;
    private string $base = '';
    private string $dbPath = '';
    private string $pw = 'admin-pass-123';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dbPath = $this->tmpDir . '/grid.db';
        [$code] = $this->runCli(['--username=admin', '--email=admin@example.com', '--password=' . $this->pw], ['SHEETS_DB_PATH' => $this->dbPath]);
        $this->assertSame(0, $code);
        [$this->server, $this->base] = $this->startPublicPhpServer(['SHEETS_DB_PATH' => $this->dbPath]);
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

    private function j(ResponseInterface $res): array
    {
        $d = json_decode((string)$res->getBody(), true);
        $this->assertIsArray($d, 'non-JSON body: ' . $res->getBody());
        return $d;
    }

    /** @return array{0:Client,1:string} a session client + its CSRF token */
    private function login(): array
    {
        $c = new Client(['base_uri' => $this->base, 'http_errors' => false, 'timeout' => 15, 'cookies' => new CookieJar(), 'allow_redirects' => false]);
        $res = $c->post('/api/session-login.php', ['json' => ['username' => 'admin', 'password' => $this->pw]]);
        $this->assertSame(200, $res->getStatusCode(), (string)$res->getBody());
        return [$c, $this->j($res)['data']['csrf_token']];
    }

    private function post(Client $c, string $csrf, string $api, array $json, int $status = 200): array
    {
        $res = $c->post("/api/$api.php", ['json' => $json, 'headers' => ['X-CSRF-Token' => $csrf]]);
        $this->assertSame($status, $res->getStatusCode(), "$api: " . $res->getBody());
        return $this->j($res);
    }

    private function get(Client $c, string $api, string $qs, int $status = 200): array
    {
        $res = $c->get("/api/$api.php?$qs");
        $this->assertSame($status, $res->getStatusCode(), "$api: " . $res->getBody());
        return $this->j($res);
    }

    private function db(): PDO
    {
        $db = new PDO('sqlite:' . $this->dbPath);
        $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        return $db;
    }

    public function testGridEndpointsOverHttp(): void
    {
        [$c, $csrf] = $this->login();
        $wb = $this->post($c, $csrf, 'create-workbook', ['title' => 'Grid'], 201)['data']['workbook'];
        $v = $wb['version'];
        $t = $this->post($c, $csrf, 'create-table', ['workbook_id' => $wb['id'], 'name' => 'Deals', 'expected_version' => $v], 201)['data'];
        $tid = $t['table']['id'];
        $v = $t['workbook']['version'];
        $cols = [];
        foreach ([['Name', 'text', []], ['Qty', 'number', []], ['Half', 'number', ['formula' => '= [Qty] / 2']]] as [$name, $type, $extra]) {
            $out = $this->post($c, $csrf, 'create-column', ['table_id' => $tid, 'name' => $name, 'col_type' => $type, 'expected_version' => $v] + $extra, 201)['data'];
            $cols[$name] = $out['column']['id'];
            $v = $out['workbook']['version'];
        }
        $this->post($c, $csrf, 'snapshot-workbook', ['workbook_id' => $wb['id'], 'change_summary' => 'Empty'], 201);

        // Paste 2 new rows + values: one request, creates appended in order, formula skipped client-side.
        $paste = $this->post($c, $csrf, 'batch-update-rows', ['table_id' => $tid, 'operation' => 'paste', 'creates' => [
            ['cells' => [(string)$cols['Name'] => 'Acme', (string)$cols['Qty'] => '4']],
            ['cells' => [(string)$cols['Name'] => 'Birch', (string)$cols['Qty'] => '10']],
            ['cells' => [(string)$cols['Name'] => 'Cobalt']],
        ]])['data'];
        $this->assertSame(['Acme', 'Birch', 'Cobalt'], array_map(static fn(array $r): string => $r['cells'][$cols['Name']], $paste['created']));
        $this->assertSame('2', $paste['created'][0]['cells'][$cols['Half']]);
        $this->assertNull($paste['revision_before']);
        [$acme, $birch, $cobalt] = array_column($paste['created'], 'id');
        // A formula column in a batch is refused as a whole.
        $res = $this->post($c, $csrf, 'batch-update-rows', ['table_id' => $tid, 'operation' => 'paste', 'updates' => [
            ['row_id' => $acme, 'expected_version' => 1, 'cells' => [(string)$cols['Half'] => '9']]]], 422);
        $this->assertSame('formula.read_only', $res['error_object']['code']);

        // Windows: limit/offset, repeated f=, sort, row_id=, locate, count_column.
        $w = $this->get($c, 'grid-rows', "table_id=$tid&limit=2&offset=1");
        $this->assertSame([$birch, $cobalt], array_column($w['data']['rows'], 'id'));
        $this->assertSame([3, 3, 1], [$w['meta']['total'], $w['meta']['matched'], $w['meta']['offset']]);
        $w = $this->get($c, 'grid-rows', "table_id=$tid&sort=-qty&f=qty:gt:1&locate=$acme&count_column={$cols['Qty']}");
        $this->assertSame([$birch, $acme], array_column($w['data']['rows'], 'id'));
        $this->assertSame([1, 2, 2], [$w['meta']['position'], $w['meta']['matched'], $w['meta']['column_values']]);
        $w = $this->get($c, 'grid-rows', "table_id=$tid&f=qty:gt:5&locate=$acme");
        $this->assertNull($w['meta']['position'], 'the filter hides it');
        $w = $this->get($c, 'grid-rows', "table_id=$tid&row_id=$cobalt,$acme");
        $this->assertSame([$cobalt, $acme], array_column($w['data']['rows'], 'id'));
        $this->assertSame([], $w['data']['errors']);
        $this->assertSame('column.not_found', $this->get($c, 'grid-rows', "table_id=$tid&count_column=999999", 404)['error_object']['code']);
        $this->assertSame('row.not_found', $this->get($c, 'grid-rows', "table_id=$tid&locate=999999", 404)['error_object']['code']);

        // Delete rows: dry run, stale = nothing deleted, then two rows cut "Before deleting 2 rows from Deals".
        $dry = $this->post($c, $csrf, 'delete-rows', ['table_id' => $tid, 'dry_run' => true, 'rows' => [['row_id' => $acme, 'expected_version' => 1]]])['data'];
        $this->assertSame([0, 0, true], [$dry['deleted'], $dry['pending_proposals'], $dry['dry_run']]);
        $res = $this->post($c, $csrf, 'delete-rows', ['table_id' => $tid, 'rows' => [['row_id' => $acme, 'expected_version' => 1], ['row_id' => $birch, 'expected_version' => 7]]], 409);
        $this->assertSame('row.version_conflict', $res['error_object']['code']);
        $del = $this->post($c, $csrf, 'delete-rows', ['table_id' => $tid, 'rows' => [['row_id' => $acme, 'expected_version' => 1], ['row_id' => $birch, 'expected_version' => 1]]])['data'];
        $this->assertSame(2, $del['deleted']);
        $this->assertSame('Before deleting 2 rows from Deals', $del['revision_before']['change_summary']);

        // Session end via sendBeacon: a form post carrying csrf_token, no header. Cuts "Edited …" and is idempotent.
        $this->post($c, $csrf, 'update-row', ['id' => $cobalt, 'expected_version' => 1, 'cells' => ['qty' => '8']]);
        $res = $c->post('/api/end-edit-session.php', ['form_params' => ['workbook_id' => (string)$wb['id'], 'csrf_token' => $csrf]]);
        $this->assertSame(200, $res->getStatusCode(), (string)$res->getBody());
        // Since "Before deleting 2 rows…": the two deleted rows (3 non-empty cells each) + Cobalt's Qty and Half.
        $this->assertSame('Edited 8 cells in Deals', $this->j($res)['data']['revision']['change_summary']);
        $res = $c->post('/api/end-edit-session.php', ['form_params' => ['workbook_id' => (string)$wb['id'], 'csrf_token' => $csrf]]);
        $this->assertNull($this->j($res)['data']['revision']);
        $res = $c->post('/api/end-edit-session.php', ['form_params' => ['workbook_id' => (string)$wb['id']]]);
        $this->assertSame(403, $res->getStatusCode(), 'CSRF is still required');

        $audit = $this->db()->query("SELECT action FROM audit_logs WHERE action IN ('rows.batch_update', 'rows.delete', 'workbook.session_end') ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame(['rows.batch_update', 'rows.delete', 'workbook.session_end'], $audit);

        // The browser download: the workbook page's Export CSV.
        $slug = $t['table']['slug'];
        $res = $c->get('/admin/export.php?wb=' . $wb['id'] . '&t=' . $slug);
        $this->assertSame(200, $res->getStatusCode());
        $this->assertSame('text/csv; charset=utf-8', $res->getHeaderLine('Content-Type'));
        $this->assertStringStartsWith('attachment; filename="', $res->getHeaderLine('Content-Disposition'));
        $this->assertSame("Name,Qty,Half\r\nCobalt,8,4", trim(ltrim((string)$res->getBody(), "\u{FEFF}")));
        $res = $c->get('/admin/export.php?wb=' . $wb['id'] . '&t=nope');
        $this->assertSame(303, $res->getStatusCode());
        $this->assertSame('/admin/workbook.php?id=' . $wb['id'], $res->getHeaderLine('Location'));
        $anon = new Client(['base_uri' => $this->base, 'http_errors' => false, 'allow_redirects' => false]);
        $this->assertSame(302, $anon->get('/admin/export.php?wb=' . $wb['id'])->getStatusCode(), 'signed-in only');
    }
}
