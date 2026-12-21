<?php
declare(strict_types=1);

namespace SanctumSheets\Tests\Integration;

use GuzzleHttp\Client;
use SanctumSheets\Tests\TestCase;
use Symfony\Component\Process\Process;

/** /share.php over real HTTP (php -S child, stopped in tearDown): headers, 404s, CSV, HEAD, 405, rate limit. */
final class SharePageHttpTest extends TestCase
{
    private const UNAVAILABLE = "This link isn't available. It may have expired or been turned off.";

    private ?Process $server = null;
    private string $base = '';
    private string $token = '';
    private string $trashedToken = '';

    protected function setUp(): void
    {
        parent::setUp();
        $dbPath = $this->tmpDir . '/share.db';
        $seed = <<<'PHP'
require $argv[1] . '/public/includes/share_page.php';
$db = sheetsGetDb();
$u = sheetsCreateUser(['username' => 'alice', 'email' => 'alice@example.com', 'password' => 'password-123'], $db);
$wb = sheetsCreateWorkbook(['title' => 'Field Notes'], $u['id'], $db);
$t = sheetsCreateTable($wb['id'], ['name' => 'Birds', 'expected_version' => 1], $u['id'], $db)['table']['id'];
$v = sheetsCreateColumn($t, ['name' => 'Name', 'expected_version' => 2], $u['id'], $db)['workbook']['version'];
sheetsCreateColumn($t, ['name' => 'Count', 'col_type' => 'number', 'expected_version' => $v], $u['id'], $db);
sheetsCreateRow($t, ['cells' => ['name' => '<b>Heron</b>', 'count' => '1200.5']], $u['id'], $db);
sheetsCreateRow($t, ['cells' => ['name' => '=cmd', 'count' => '3']], $u['id'], $db);
$s = sheetsEnableShare($db, $u, $wb['id']);
$w2 = sheetsCreateWorkbook(['title' => 'Gone'], $u['id'], $db);
$s2 = sheetsEnableShare($db, $u, $w2['id']);
sheetsTrashWorkbook($w2['id'], $u['id'], null, $db);
echo json_encode(['token' => $s['share_token'], 'trashed' => $s2['share_token']]);
PHP;
        $p = new Process([PHP_BINARY, '-r', $seed, realpath(__DIR__ . '/../../..')], null, ['SHEETS_DB_PATH' => $dbPath]);
        $p->run();
        $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput() . $p->getOutput());
        $seeded = json_decode($p->getOutput(), true);
        $this->token = $seeded['token'];
        $this->trashedToken = $seeded['trashed'];
        [$this->server, $this->base] = $this->startPublicPhpServer(['SHEETS_DB_PATH' => $dbPath, 'SHEETS_RATE_LIMIT_SHARE_HTML' => '15']);
    }

    protected function tearDown(): void
    {
        if ($this->server !== null) {
            $this->server->stop(2, SIGKILL);
            $this->server = null;
        }
        parent::tearDown();
    }

    private function client(): Client
    {
        return new Client(['base_uri' => $this->base, 'http_errors' => false, 'timeout' => 10, 'allow_redirects' => false]);
    }

    private function assertShareHeaders(\Psr\Http\Message\ResponseInterface $res): void
    {
        $this->assertSame('noindex, nofollow', $res->getHeaderLine('X-Robots-Tag'));
        $this->assertSame('no-referrer', $res->getHeaderLine('Referrer-Policy'));
        $this->assertSame('private, no-store', $res->getHeaderLine('Cache-Control'));
        $this->assertStringNotContainsString('same-origin', $res->getHeaderLine('Referrer-Policy'));
        $this->assertSame('', $res->getHeaderLine('Set-Cookie'), 'no session');
    }

    public function testPageCsvNotFoundHeadAndMethodOverHttp(): void
    {
        $c = $this->client();
        $res = $c->get('/share.php?token=' . $this->token);
        $this->assertSame(200, $res->getStatusCode());
        $this->assertShareHeaders($res);
        $this->assertSame('text/html; charset=utf-8', $res->getHeaderLine('Content-Type'));
        $html = (string)$res->getBody();
        $this->assertStringStartsWith("<!doctype html>\n<html lang=\"en\" data-bs-theme=\"light\" style=\"--share-accent:#0047ff\">", $html);
        $this->assertStringContainsString('<meta name="robots" content="noindex">', $html);
        $this->assertStringContainsString('<h1 class="share-title">Field Notes</h1>', $html);
        $this->assertStringContainsString('&lt;b&gt;Heron&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('<b>Heron</b>', $html);
        $this->assertStringContainsString('data-share-num="1200.5"', $html);
        $this->assertStringNotContainsString('data-skin-comp', $html);

        foreach (['assets/share.css?v=1', 'assets/js/share.js?v=1', 'assets/vendor/bootstrap/5.3.3/bootstrap.min.css'] as $asset) {
            $this->assertSame(200, $c->get('/' . $asset)->getStatusCode(), $asset);
        }

        $csv = $c->get('/share.php?token=' . $this->token . '&format=csv');
        $this->assertSame(200, $csv->getStatusCode());
        $this->assertShareHeaders($csv);
        $this->assertSame('text/csv; charset=utf-8', $csv->getHeaderLine('Content-Type'));
        $this->assertSame('attachment; filename="field-notes-birds.csv"', $csv->getHeaderLine('Content-Disposition'));
        $this->assertSame("\xEF\xBB\xBFName,Count\r\n<b>Heron</b>,1200.5\r\n'=cmd,3\r\n", (string)$csv->getBody());

        $bodies = [];
        foreach ([str_repeat('0', 32), 'not a token', $this->trashedToken, ''] as $tok) {
            $r = $c->get('/share.php?token=' . rawurlencode($tok));
            $this->assertSame(404, $r->getStatusCode(), $tok);
            $this->assertShareHeaders($r);
            $bodies[] = (string)$r->getBody();
        }
        $this->assertCount(1, array_unique($bodies), 'identical 404 bodies');
        $this->assertStringContainsString(self::UNAVAILABLE, $bodies[0]);
        $r = $c->get('/share.php?token=' . $this->trashedToken . '&format=csv');
        $this->assertSame(404, $r->getStatusCode());
        $this->assertSame($bodies[0], (string)$r->getBody());

        $head = $c->head('/share.php?token=' . $this->token);
        $this->assertSame(200, $head->getStatusCode());
        $this->assertShareHeaders($head);
        $this->assertSame('', (string)$head->getBody());

        $post = $c->post('/share.php?token=' . $this->token);
        $this->assertSame(405, $post->getStatusCode());
        $this->assertSame('GET, HEAD', $post->getHeaderLine('Allow'));
        $this->assertShareHeaders($post);
    }

    public function testPerIpRateLimitOverHttp(): void
    {
        $c = $this->client();
        $statuses = [];
        for ($i = 0; $i < 15; $i++) {
            $statuses[] = $c->get('/share.php?token=' . ($i % 2 ? 'nope' : $this->token))->getStatusCode();
        }
        $this->assertSame([200, 404], array_values(array_unique($statuses)), 'page and 404 hits share one bucket');
        $last = $c->get('/share.php?token=' . $this->token);
        $this->assertSame(429, $last->getStatusCode());
        $this->assertShareHeaders($last);
        $this->assertGreaterThanOrEqual(1, (int)$last->getHeaderLine('Retry-After'));
    }
}
