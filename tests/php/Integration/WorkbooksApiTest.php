<?php
declare(strict_types=1);

namespace SanctumSheets\Tests\Integration;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use PDO;
use Psr\Http\Message\ResponseInterface;
use SanctumSheets\Tests\TestCase;
use Symfony\Component\Process\Process;

final class WorkbooksApiTest extends TestCase
{
    private ?Process $server = null;
    private string $base = '';
    private string $dbPath = '';
    private string $adminPw = 'admin-pass-123';
    private string $adminKey = '';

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
        [$c, $csrf] = $this->login();
        $res = $c->post('/api/create-api-key.php', ['json' => ['name' => 'admin-key'], 'headers' => ['X-CSRF-Token' => $csrf]]);
        $this->assertSame(201, $res->getStatusCode());
        $this->adminKey = $this->j($res)['data']['api_key']['api_key'];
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

    private function code(ResponseInterface $res): string
    {
        return $this->j($res)['error_object']['code'] ?? '';
    }

    /** @return array{0:Client,1:string} */
    private function login(string $user = 'admin', ?string $pw = null): array
    {
        $c = $this->client(new CookieJar());
        $res = $c->post('/api/session-login.php', ['json' => ['username' => $user, 'password' => $pw ?? $this->adminPw]]);
        $this->assertSame(200, $res->getStatusCode(), (string)$res->getBody());
        return [$c, $this->j($res)['data']['csrf_token']];
    }

    private function post(string $api, array $json, ?string $key = null): ResponseInterface
    {
        return $this->client()->post("/api/$api.php", ['json' => $json, 'headers' => ['X-API-Key' => $key ?? $this->adminKey]]);
    }

    private function get(string $api, array $query = [], ?string $key = null): ResponseInterface
    {
        return $this->client()->get("/api/$api.php", ['query' => $query, 'headers' => ['X-API-Key' => $key ?? $this->adminKey]]);
    }

    /** POST expecting $status; returns data. */
    private function ok(string $api, array $json, int $status = 200, ?string $key = null): array
    {
        $res = $this->post($api, $json, $key);
        $this->assertSame($status, $res->getStatusCode(), "$api: " . $res->getBody());
        $body = $this->j($res);
        $this->assertTrue($body['success']);
        return $body['data'];
    }

    private function db(): PDO
    {
        $db = new PDO('sqlite:' . $this->dbPath);
        $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        return $db;
    }

    /** Create an agent with an API key and the given global policy level (null = no policy row). */
    private function agentKey(string $name, ?string $level): array
    {
        $res = $this->post('create-user', ['username' => $name, 'email' => "$name@example.com", 'account_type' => 'agent']);
        $this->assertSame(201, $res->getStatusCode());
        $id = $this->j($res)['data']['user']['id'];
        $key = $this->ok('create-api-key', ['name' => "$name-key", 'user_id' => $id], 201)['api_key']['api_key'];
        $db = $this->db();
        if ($level === null) {
            $db->prepare('DELETE FROM agent_policies WHERE agent_user_id = :u')->execute([':u' => $id]);
        } else {
            $db->prepare('UPDATE agent_policies SET level = :l WHERE agent_user_id = :u')->execute([':l' => $level, ':u' => $id]);
        }
        return [$id, $key];
    }

    public function testFullGridLifecycleOverHttp(): void
    {
        // Workbook
        $wb = $this->ok('create-workbook', ['title' => 'Sales Pipeline'], 201)['workbook'];
        $this->assertSame([1, 'sales-pipeline'], [$wb['version'], $wb['slug']]);
        $this->assertSame('workbook.slug_exists', $this->code($this->post('create-workbook', ['title' => 'X', 'slug' => 'sales-pipeline'])));
        $this->assertSame('validation.invalid_title', $this->code($this->post('create-workbook', ['title' => ''])));
        $id = $wb['id'];

        // Tables + columns
        $t = $this->ok('create-table', ['workbook_id' => $id, 'name' => 'Deals', 'expected_version' => 1], 201);
        $tid = $t['table']['id'];
        $this->assertSame(2, $t['workbook']['version']);
        $name = $this->ok('create-column', ['table_id' => $tid, 'name' => 'Name', 'expected_version' => 2], 201)['column'];
        $amt = $this->ok('create-column', ['table_id' => $tid, 'name' => 'Amount', 'col_type' => 'number', 'expected_version' => 3], 201)['column'];
        $stage = $this->ok('create-column', ['table_id' => $tid, 'name' => 'Stage', 'col_type' => 'single_select',
            'options_json' => '[{"label":"Lead","slot":1},{"label":"Won","slot":2}]', 'expected_version' => 4], 201)['column'];
        $dbl = $this->ok('create-column', ['table_id' => $tid, 'name' => 'Double', 'col_type' => 'number', 'formula' => '= [Amount] * 2', 'expected_version' => 5], 201)['column'];
        $this->assertSame("= [#{$amt['id']}] * 2", $dbl['formula'], 'stored with id-keyed refs');
        $this->assertSame('validation.invalid_options', $this->code($this->post('create-column', ['table_id' => $tid, 'name' => 'S', 'col_type' => 'single_select', 'options' => [['label' => 'x', 'slot' => 9]], 'expected_version' => 6])));
        $res = $this->post('create-column', ['table_id' => $tid, 'name' => 'Late', 'expected_version' => 2]);
        $this->assertSame(409, $res->getStatusCode());
        $this->assertSame('workbook.version_conflict', $this->code($res));
        $this->assertSame(6, $this->j($res)['current_version']);
        $this->assertCount(4, $this->j($res)['workbook']['tables'][0]['columns'], 'live workbook snapshot');

        $cols = $this->j($this->get('list-columns', ['table_id' => $tid]));
        $this->assertSame(4, $cols['meta']['count']);
        $this->assertSame(['name', 'amount', 'stage', 'double'], array_column($cols['data']['columns'], 'slug'));
        $upCol = $this->ok('update-column', ['id' => $name['id'], 'name' => 'Company', 'expected_version' => 6]);
        $this->assertSame('Company', $upCol['column']['name']);
        $this->assertSame(7, $upCol['workbook']['version']);

        // Rows
        $r1 = $this->ok('create-row', ['table_id' => $tid, 'cells' => ['name' => 'Acme', 'amount' => '12.5', 'stage' => 'Lead']], 201)['row'];
        $r2 = $this->ok('create-row', ['table_id' => $tid], 201)['row'];
        $this->assertSame([1, 1, 2], [$r1['version'], $r2['version'], $r2['sort_order']]);
        $this->assertSame('25', $r1['cells'][(string)$dbl['id']], 'formula evaluated into the stored cell');
        $this->assertSame('0', $r2['cells'][(string)$dbl['id']], 'empty Number is 0 in arithmetic');
        $this->assertSame('validation.invalid_cell', $this->code($this->post('create-row', ['table_id' => $tid, 'cells' => ['amount' => 'twelve']])));
        $this->assertSame('validation.invalid_cell', $this->code($this->post('update-row', ['id' => $r1['id'], 'expected_version' => 1, 'cells' => ['stage' => 'Lost']])));
        $this->assertSame('validation.missing_expected_version', $this->code($this->post('update-row', ['id' => $r1['id'], 'cells' => ['name' => 'x']])));

        $s1 = $this->ok('update-row', ['id' => $r1['id'], 'expected_version' => 1, 'cells' => ['name' => 'Acme Corp', 'stage' => 'Won']]);
        $this->assertSame(2, $s1['row']['version']);
        $s2 = $this->ok('update-row', ['id' => $r2['id'], 'expected_version' => 1, 'cells' => [(string)$amt['id'] => -3]]);
        $this->assertSame('-3', $s2['row']['cells'][(string)$amt['id']]);
        $this->assertSame('-6', $s2['row']['cells'][(string)$dbl['id']], 'recomputed on row save');
        $stale = $this->post('update-row', ['id' => $r1['id'], 'expected_version' => 1, 'cells' => ['name' => 'Overwrite?']]);
        $this->assertSame(409, $stale->getStatusCode());
        $this->assertSame('row.version_conflict', $this->code($stale));
        $this->assertSame('Acme Corp', $this->j($stale)['row']['cells'][(string)$name['id']]);
        $this->assertSame(2, $this->j($stale)['row']['version']);

        $got = $this->j($this->get('get-row', ['id' => $r1['id']]))['data']['row'];
        $this->assertSame('Acme Corp', $got['cells'][(string)$name['id']]);
        $rows = $this->j($this->get('list-rows', ['table_id' => $tid, 'limit' => 1]));
        $this->assertSame([$r1['id']], array_column($rows['data']['rows'], 'id'));

        $full = $this->j($this->get('get-workbook', ['id' => $id, 'include_rows' => 1]))['data'];
        $this->assertSame(7, $full['workbook']['version'], 'row saves did not bump the workbook version');
        $this->assertSame('Sales Pipeline', $full['workbook']['title']);
        $this->assertCount(2, $full['tables'][0]['rows']);
        $this->assertArrayNotHasKey('rows', $this->j($this->get('get-workbook', ['id' => $id]))['data']['tables'][0]);
        $this->assertSame(1, $this->j($this->get('list-tables', ['workbook_id' => $id]))['meta']['count']);
        $this->assertSame(1, $this->j($this->get('list-workbooks'))['meta']['count']);

        // Snapshot, mutate, restore as new version
        $snap = $this->ok('snapshot-workbook', ['workbook_id' => $id, 'change_summary' => 'Before cleanup'], 201);
        $this->assertSame(8, $snap['revision']['version']);
        $this->ok('delete-row', ['id' => $r2['id'], 'expected_version' => 2]);
        $this->assertSame('row.not_found', $this->code($this->get('get-row', ['id' => $r2['id']])));
        // B5 (VISUAL-SPEC §8.1): the row delete since v8 makes the column delete cut "Before deleting column Stage" (v9)
        // before its own after-change revision (v10). Later risky ops with no row writes in between cut nothing extra.
        $this->assertSame(10, $this->ok('delete-column', ['id' => $stage['id'], 'expected_version' => 8])['workbook']['version']);
        $this->ok('update-table', ['id' => $tid, 'name' => 'Renamed', 'expected_version' => 10]);
        $extra = $this->ok('create-table', ['workbook_id' => $id, 'name' => 'Extra', 'expected_version' => 11], 201);
        $del = $this->ok('delete-table', ['id' => $extra['table']['id'], 'expected_version' => 12]);
        $this->assertTrue($del['deleted']);
        $upWb = $this->ok('update-workbook', ['id' => $id, 'title' => 'Renamed WB', 'expected_version' => 13]);
        $this->assertSame(14, $upWb['workbook']['version']);

        $revs = $this->j($this->get('list-workbook-revisions', ['workbook_id' => $id]));
        $this->assertSame(14, $revs['meta']['count']);
        $this->assertSame(14, $revs['data']['revisions'][0]['version']);
        $summaries = array_column($revs['data']['revisions'], 'change_summary', 'version');
        $this->assertSame('Before deleting column Stage', $summaries[9]);
        $this->assertStringStartsWith('Deleted column "Stage"', $summaries[10]);
        $this->assertStringStartsWith('Deleted table "Extra"', $summaries[13], 'no before-cut without row writes since the latest revision');
        $this->assertArrayNotHasKey('snapshot', $revs['data']['revisions'][0]);
        $rev = $this->j($this->get('get-workbook-revision', ['workbook_id' => $id, 'version' => 8]))['data']['revision'];
        $this->assertSame('Before cleanup', $rev['change_summary']);
        $this->assertSame("= [#{$amt['id']}] * 2", array_column($rev['snapshot']['tables'][0]['columns'], null, 'slug')['double']['formula']);
        $this->assertSame('revision.not_found', $this->code($this->get('get-workbook-revision', ['workbook_id' => $id, 'version' => 99])));

        $this->assertSame('validation.missing_expected_version', $this->code($this->post('restore-workbook-revision', ['workbook_id' => $id, 'version' => 8])));
        $restored = $this->ok('restore-workbook-revision', ['workbook_id' => $id, 'version' => 8, 'expected_version' => 14]);
        $this->assertSame(15, $restored['workbook']['version']);
        $this->assertSame('Sales Pipeline', $restored['workbook']['title']);
        $after = $this->j($this->get('get-workbook', ['id' => $id, 'include_rows' => 'true']))['data'];
        $this->assertSame(['Deals'], array_column($after['tables'], 'name'));
        $this->assertSame(['name', 'amount', 'stage', 'double'], array_column($after['tables'][0]['columns'], 'slug'));
        $this->assertSame([$r1['id'], $r2['id']], array_column($after['tables'][0]['rows'], 'id'));
        $this->assertSame('Won', $after['tables'][0]['rows'][0]['cells'][(string)$stage['id']]);

        // Trash / restore
        $trash = $this->ok('delete-workbook', ['id' => $id]);
        $this->assertNotNull($trash['workbook']['trashed_at']);
        $this->assertSame(0, $this->j($this->get('list-workbooks'))['meta']['count']);
        $this->assertSame(1, $this->j($this->get('list-workbooks', ['include_trashed' => 1]))['meta']['count']);
        $this->assertSame('workbook.not_found', $this->code($this->get('get-workbook', ['id' => $id])));
        $this->assertSame(200, $this->get('get-workbook', ['id' => $id, 'include_trashed' => 1])->getStatusCode());
        $this->assertSame('workbook.trashed', $this->code($this->post('update-row', ['id' => $r1['id'], 'expected_version' => 3, 'cells' => ['name' => 'x']])));
        $this->assertSame('table.not_found', $this->code($this->get('list-rows', ['table_id' => $tid])));
        $this->assertSame(0, (int)$this->db()->query("SELECT COUNT(*) FROM sheets_fts WHERE workbook_id = $id")->fetchColumn());
        $back = $this->ok('restore-workbook', ['id' => $id]);
        $this->assertNull($back['workbook']['trashed_at']);
        $this->assertSame('workbook.not_trashed', $this->code($this->post('restore-workbook', ['id' => $id])));
        $hit = $this->db()->query("SELECT row_id FROM sheets_fts WHERE sheets_fts MATCH 'acme'")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame([$r1['id']], array_map('intval', $hit));

        // Audit: actions present, never cell values or snapshots.
        $audit = $this->db()->query('SELECT action, details_json FROM audit_logs ORDER BY id')->fetchAll();
        $actions = array_column($audit, 'action');
        foreach (['workbook.create', 'workbook.update', 'workbook.trash', 'workbook.restore', 'workbook.snapshot', 'workbook.revision_restore',
                     'table.create', 'table.update', 'table.delete', 'column.create', 'column.update', 'column.delete',
                     'row.create', 'row.update', 'row.delete'] as $a) {
            $this->assertContains($a, $actions);
        }
        $all = implode("\n", array_column($audit, 'details_json'));
        foreach (['Acme', '12.5', 'Won', '$Amount', 'snapshot_json', '"tables"'] as $secret) {
            $this->assertStringNotContainsString($secret, $all);
        }
    }

    public function testAuthCsrfAndAgentPolicy(): void
    {
        $id = $this->ok('create-workbook', ['title' => 'Policy'], 201)['workbook']['id'];
        $tid = $this->ok('create-table', ['workbook_id' => $id, 'name' => 'T', 'expected_version' => 1], 201)['table']['id'];
        $this->ok('create-column', ['table_id' => $tid, 'name' => 'Name', 'expected_version' => 2], 201);
        $row = $this->ok('create-row', ['table_id' => $tid], 201)['row'];

        // Unauthenticated
        $anon = $this->client();
        foreach (['list-workbooks', 'get-workbook', 'list-rows', 'list-workbook-revisions'] as $api) {
            $res = $anon->get("/api/$api.php?id=$id");
            $this->assertSame(401, $res->getStatusCode(), $api);
            $this->assertSame('auth.required', $this->code($res));
        }
        $this->assertSame(401, $anon->post('/api/create-workbook.php', ['json' => ['title' => 'x']])->getStatusCode());
        $this->assertSame(401, $anon->post('/api/update-row.php', ['json' => ['id' => $row['id']]])->getStatusCode());

        // Session writes need CSRF; reads do not.
        [$c, $csrf] = $this->login();
        $res = $c->post('/api/create-workbook.php', ['json' => ['title' => 'Via session']]);
        $this->assertSame(403, $res->getStatusCode());
        $this->assertSame('auth.csrf_invalid', $this->code($res));
        $this->assertSame(403, $c->post('/api/update-row.php', ['json' => ['id' => $row['id'], 'expected_version' => 1, 'cells' => ['name' => 'x']]])->getStatusCode());
        $this->assertSame(201, $c->post('/api/create-workbook.php', ['json' => ['title' => 'Via session'], 'headers' => ['X-CSRF-Token' => $csrf]])->getStatusCode());
        $this->assertSame(200, $c->get('/api/list-workbooks.php')->getStatusCode());

        // Members (human, non-admin) may CRUD.
        $this->ok('create-user', ['username' => 'mem', 'email' => 'mem@example.com', 'password' => 'member-pass-1'], 201);
        [$mc, $mcsrf] = $this->login('mem', 'member-pass-1');
        $res = $mc->post('/api/update-row.php', ['json' => ['id' => $row['id'], 'expected_version' => 1, 'cells' => ['name' => 'by member']], 'headers' => ['X-CSRF-Token' => $mcsrf]]);
        $this->assertSame(200, $res->getStatusCode(), (string)$res->getBody());
        $v = 2;

        // Agents: propose (and missing policy) may read but not write.
        [, $propKey] = $this->agentKey('proposer', 'propose');
        [, $noneKey] = $this->agentKey('nopolicy', null);
        [, $roKey] = $this->agentKey('reader', 'read_only');
        foreach ([$propKey, $noneKey, $roKey] as $key) {
            $this->assertSame(200, $this->get('get-workbook', ['id' => $id], $key)->getStatusCode());
            $this->assertSame(200, $this->get('list-rows', ['table_id' => $tid], $key)->getStatusCode());
            $this->assertSame(200, $this->get('list-workbook-revisions', ['workbook_id' => $id], $key)->getStatusCode());
            $res = $this->post('update-row', ['id' => $row['id'], 'expected_version' => $v, 'cells' => ['name' => 'agent']], $key);
            $this->assertSame(403, $res->getStatusCode());
            $this->assertSame('policy.write_denied', $this->code($res));
            foreach ([
                ['create-workbook', ['title' => 'A']],
                ['update-workbook', ['id' => $id, 'title' => 'A', 'expected_version' => 3]],
                ['delete-workbook', ['id' => $id]],
                ['restore-workbook', ['id' => $id]],
                ['create-table', ['workbook_id' => $id, 'name' => 'A', 'expected_version' => 3]],
                ['update-table', ['id' => $tid, 'name' => 'A', 'expected_version' => 3]],
                ['delete-table', ['id' => $tid, 'expected_version' => 3]],
                ['create-column', ['table_id' => $tid, 'name' => 'A', 'expected_version' => 3]],
                ['update-column', ['id' => 1, 'name' => 'A', 'expected_version' => 3]],
                ['delete-column', ['id' => 1, 'expected_version' => 3]],
                ['create-row', ['table_id' => $tid]],
                ['delete-row', ['id' => $row['id'], 'expected_version' => $v]],
                ['snapshot-workbook', ['workbook_id' => $id]],
                ['restore-workbook-revision', ['workbook_id' => $id, 'version' => 1, 'expected_version' => 3]],
                ['acquire-workbook-lease', ['id' => $id]],
            ] as [$api, $body]) {
                $this->assertSame(403, $this->post($api, $body, $key)->getStatusCode(), $api);
            }
        }
        $this->assertSame('by member', $this->j($this->get('get-row', ['id' => $row['id']]))['data']['row']['cells'][array_key_first($row['cells'])]);

        // full_manage may write.
        [$fullId, $fullKey] = $this->agentKey('manager', 'full_manage');
        $res = $this->post('update-row', ['id' => $row['id'], 'expected_version' => $v, 'cells' => ['name' => 'by agent']], $fullKey);
        $this->assertSame(200, $res->getStatusCode(), (string)$res->getBody());
        $this->assertSame(3, $this->j($res)['data']['row']['version']);
        $this->assertSame(201, $this->post('create-row', ['table_id' => $tid], $fullKey)->getStatusCode());
        // ...unless a workbook override says otherwise.
        $this->db()->prepare("INSERT INTO agent_policies (agent_user_id, workbook_id, level, created_at, updated_at) VALUES (:u, :w, 'propose', 'x', 'x')")
            ->execute([':u' => $fullId, ':w' => $id]);
        $this->assertSame('policy.write_denied', $this->code($this->post('update-row', ['id' => $row['id'], 'expected_version' => 3, 'cells' => ['name' => 'no']], $fullKey)));
    }

    public function testLeaseOverHttpNeverBlocksACorrectSave(): void
    {
        $id = $this->ok('create-workbook', ['title' => 'Lease'], 201)['workbook']['id'];
        $this->ok('create-user', ['username' => 'bob', 'email' => 'bob@example.com', 'password' => 'bob-pass-123'], 201);
        [$bob, $bcsrf] = $this->login('bob', 'bob-pass-123');
        $h = ['headers' => ['X-CSRF-Token' => $bcsrf]];

        $res = $bob->post('/api/acquire-workbook-lease.php', ['json' => ['id' => $id]] + $h);
        $this->assertSame(200, $res->getStatusCode());
        $lease = $this->j($res)['data']['lease'];
        $this->assertTrue($lease['active']);

        $held = $this->post('acquire-workbook-lease', ['id' => $id]);
        $this->assertSame(409, $held->getStatusCode());
        $this->assertSame('lease.held', $this->code($held));
        $this->assertSame($lease['locked_by'], $this->j($held)['lease']['locked_by']);
        $this->assertSame('lease.not_held', $this->code($this->post('renew-workbook-lease', ['id' => $id])));

        // Admin saves structure while bob holds the lease: correct expected_version wins.
        $t = $this->ok('create-table', ['workbook_id' => $id, 'name' => 'T', 'expected_version' => 1], 201);
        $this->assertTrue($t['workbook']['lease']['active']);

        $this->assertSame(200, $bob->post('/api/renew-workbook-lease.php', ['json' => ['id' => $id]] + $h)->getStatusCode());
        $forced = $this->ok('acquire-workbook-lease', ['id' => $id, 'force' => true]);
        $this->assertNotSame($lease['locked_by'], $forced['lease']['locked_by']);
        $this->assertSame('lease.held', $this->code($bob->post('/api/release-workbook-lease.php', ['json' => ['id' => $id]] + $h)));
        $this->assertFalse($this->ok('release-workbook-lease', ['id' => $id])['lease']['active']);

        // Expired = no lease.
        $this->assertSame(200, $bob->post('/api/acquire-workbook-lease.php', ['json' => ['id' => $id]] + $h)->getStatusCode());
        $this->db()->exec("UPDATE workbooks SET lock_expires_at = '2000-01-01T00:00:00Z' WHERE id = $id");
        $this->assertFalse($this->j($this->get('get-workbook', ['id' => $id]))['data']['workbook']['lease']['active']);
        $this->assertTrue($this->ok('acquire-workbook-lease', ['id' => $id])['lease']['active']);

        $actions = $this->db()->query("SELECT action FROM audit_logs WHERE action LIKE 'workbook.lease%'")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertContains('workbook.lease_acquire', $actions);
        $this->assertContains('workbook.lease_renew', $actions);
        $this->assertContains('workbook.lease_release', $actions);
    }

    public function testRequestErrorsUseTheStandardEnvelope(): void
    {
        $this->assertSame(405, $this->get('create-workbook')->getStatusCode());
        $this->assertSame(405, $this->post('list-workbooks', [])->getStatusCode());
        $res = $this->client()->post('/api/create-workbook.php', ['body' => '{bad', 'headers' => ['Content-Type' => 'application/json', 'X-API-Key' => $this->adminKey]]);
        $this->assertSame('request.invalid_json', $this->code($res));
        $this->assertSame('validation.missing_id', $this->code($this->get('get-workbook')));
        $this->assertSame('validation.missing_workbook_id', $this->code($this->post('create-table', ['name' => 'x'])));
        foreach ([
            ['update-workbook', ['id' => 999, 'title' => 'x', 'expected_version' => 1], 'workbook.not_found'],
            ['update-table', ['id' => 999, 'name' => 'x', 'expected_version' => 1], 'table.not_found'],
            ['update-column', ['id' => 999, 'name' => 'x', 'expected_version' => 1], 'column.not_found'],
            ['update-row', ['id' => 999, 'expected_version' => 1, 'cells' => ['a' => 1]], 'row.not_found'],
            ['restore-workbook-revision', ['workbook_id' => 999, 'version' => 1, 'expected_version' => 1], 'workbook.not_found'],
        ] as [$api, $body, $code]) {
            $res = $this->post($api, $body);
            $this->assertSame(404, $res->getStatusCode(), $api);
            $this->assertSame($code, $this->code($res));
            $this->assertFalse($this->j($res)['success']);
        }
        $this->assertSame('workbook.not_found', $this->code($this->get('list-tables', ['workbook_id' => 999])));
        $this->assertSame('table.not_found', $this->code($this->get('list-columns', ['table_id' => 999])));
        $this->assertSame('workbook.not_found', $this->code($this->get('list-workbook-revisions', ['workbook_id' => 999])));

        // 413 over HTTP: oversize the workbook directly, then ask for a snapshot.
        $id = $this->ok('create-workbook', ['title' => 'Big'], 201)['workbook']['id'];
        $res = $this->post('update-workbook', ['id' => $id, 'title' => 'x']);
        $this->assertSame(400, $res->getStatusCode());
        $this->assertSame('validation.missing_expected_version', $this->code($res));
        $this->assertSame('validation.missing_version', $this->code($this->get('get-workbook-revision', ['workbook_id' => $id])));
        $tid = $this->ok('create-table', ['workbook_id' => $id, 'name' => 'T', 'expected_version' => 1], 201)['table']['id'];
        $col = $this->ok('create-column', ['table_id' => $tid, 'name' => 'C', 'expected_version' => 2], 201)['column']['id'];
        $db = $this->db();
        $db->exec('BEGIN');
        $big = str_repeat('z', 10000);
        for ($i = 0; $i < 900; $i++) {
            $db->exec("INSERT INTO sheet_rows (table_id, created_at, updated_at) VALUES ($tid, 'x', 'x')");
            $db->prepare("INSERT INTO sheet_cells (row_id, column_id, value_text, created_at, updated_at) VALUES (:r, $col, :v, 'x', 'x')")
                ->execute([':r' => $db->lastInsertId(), ':v' => $big]);
        }
        $db->exec('COMMIT');
        $res = $this->post('snapshot-workbook', ['workbook_id' => $id]);
        $this->assertSame(413, $res->getStatusCode());
        $this->assertSame('revision.snapshot_too_large', $this->code($res));
        $this->assertSame(3, (int)$db->query("SELECT version FROM workbooks WHERE id = $id")->fetchColumn());
    }
}
