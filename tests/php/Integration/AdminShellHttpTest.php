<?php
declare(strict_types=1);

namespace SanctumSheets\Tests\Integration;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use SanctumSheets\Tests\TestCase;
use Symfony\Component\Process\Process;

/**
 * The P5-1 admin shell over real HTTP (php -S child, stopped in tearDown): root redirect, login with
 * CSRF, the session cookie, the forced password change, skins, sign out, and /share.php staying unskinned.
 */
final class AdminShellHttpTest extends TestCase
{
    private ?Process $server = null;
    private string $base = '';
    /** @var array<string,mixed> */
    private array $seed = [];

    protected function setUp(): void
    {
        parent::setUp();
        $dbPath = $this->tmpDir . '/shell.db';
        $seed = <<<'PHP'
require $argv[1] . '/public/includes/workbooks.php';
require $argv[1] . '/public/includes/share_page.php';
$db = sheetsGetDb();
$admin = sheetsCreateUser(['username' => 'mark', 'email' => 'mark@example.com', 'password' => 'password-123', 'role' => 'admin'], $db);
sheetsCreateUser(['username' => 'newbie', 'email' => 'newbie@example.com', 'password' => 'password-123', 'must_change_password' => true], $db);
sheetsCreateUser(['username' => 'robot', 'email' => 'robot@example.com', 'password' => 'password-123', 'account_type' => 'agent'], $db);
$live = sheetsCreateWorkbookForUi($admin['id'], 'Budget 2027', $db)['workbook'];
$gone = sheetsCreateWorkbookForUi($admin['id'], 'Old plans', $db)['workbook'];
sheetsTrashWorkbook($gone['id'], $admin['id'], null, $db);
$share = sheetsEnableShare($db, $admin, $live['id']);
$key = sheetsCreateApiKey($admin['id'], 'test', [], 'standard', $db);
echo json_encode(['live' => $live['id'], 'gone' => $gone['id'], 'token' => $share['share_token'], 'key' => $key['api_key']]);
PHP;
        $p = new Process([PHP_BINARY, '-r', $seed, realpath(__DIR__ . '/../../..')], null, ['SHEETS_DB_PATH' => $dbPath]);
        $p->run();
        $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput() . $p->getOutput());
        $this->seed = json_decode($p->getOutput(), true);
        [$this->server, $this->base] = $this->startPublicPhpServer(['SHEETS_DB_PATH' => $dbPath]);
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
        return new Client([
            'base_uri' => $this->base, 'http_errors' => false, 'timeout' => 10,
            'allow_redirects' => false, 'cookies' => $jar ?? new CookieJar(),
        ]);
    }

    private function csrfFrom(string $html): string
    {
        $this->assertMatchesRegularExpression('/name="csrf_token" value="([0-9a-f]{64})"/', $html);
        preg_match('/name="csrf_token" value="([0-9a-f]{64})"/', $html, $m);
        return $m[1];
    }

    /** @return array{0:Client,1:CookieJar} */
    private function signIn(string $username = 'mark'): array
    {
        $jar = new CookieJar();
        $c = $this->client($jar);
        $token = $this->csrfFrom((string)$c->get('/admin/login.php')->getBody());
        $res = $c->post('/admin/login.php', ['form_params' => ['csrf_token' => $token, 'username' => $username, 'password' => 'password-123', 'next' => '/admin/index.php']]);
        $this->assertSame(303, $res->getStatusCode(), (string)$res->getBody());
        return [$c, $jar];
    }

    public function testRootAndUnauthenticatedPagesRedirectToLogin(): void
    {
        $c = $this->client();
        $res = $c->get('/');
        $this->assertSame(302, $res->getStatusCode());
        $this->assertSame('/admin/login.php', $res->getHeaderLine('Location'));
        foreach (['index', 'settings', 'workbook', 'import', 'history', 'proposals', 'agents'] as $page) {
            $res = $c->get("/admin/$page.php");
            $this->assertSame(302, $res->getStatusCode(), $page);
            $this->assertStringStartsWith('/admin/login.php?next=', $res->getHeaderLine('Location'), $page);
        }
        $login = $c->get('/admin/login.php');
        $this->assertSame(200, $login->getStatusCode());
        $this->assertStringContainsString('data-skin-comp="hey"', (string)$login->getBody());
    }

    public function testLoginCookieCsrfBadPasswordAndAgentRefusal(): void
    {
        $jar = new CookieJar();
        $c = $this->client($jar);
        $token = $this->csrfFrom((string)$c->get('/admin/login.php')->getBody());

        $res = $c->post('/admin/login.php', ['form_params' => ['csrf_token' => 'nope', 'username' => 'mark', 'password' => 'password-123']]);
        $this->assertSame(403, $res->getStatusCode(), 'bad CSRF');
        $res = $c->post('/admin/login.php', ['form_params' => ['csrf_token' => $token, 'username' => 'mark', 'password' => 'wrong-pass']]);
        $this->assertSame(401, $res->getStatusCode(), 'bad password');
        $res = $c->post('/admin/login.php', ['form_params' => ['csrf_token' => $token, 'username' => 'robot', 'password' => 'password-123']]);
        $this->assertNotSame(303, $res->getStatusCode(), 'agents cannot sign in to the admin UI');

        $res = $c->post('/admin/login.php', ['form_params' => ['csrf_token' => $token, 'username' => 'mark', 'password' => 'password-123', 'next' => '/admin/settings.php']]);
        $this->assertSame(303, $res->getStatusCode());
        $this->assertSame('/admin/settings.php', $res->getHeaderLine('Location'));
        $cookie = $jar->getCookieByName('sanctum_sheets_session');
        $this->assertNotNull($cookie, 'session cookie name is unchanged');
        $this->assertTrue($cookie->getHttpOnly());

        $home = $c->get('/admin/index.php');
        $this->assertSame(200, $home->getStatusCode());
        $html = (string)$home->getBody();
        $this->assertStringContainsString('<html lang="en" data-bs-theme="light" data-skin-comp="hey">', $html);
        $this->assertStringContainsString('Budget 2027', $html);
        $this->assertStringContainsString('id="sheet-trash"', $html);
    }

    public function testForcedPasswordChange(): void
    {
        [$c] = $this->signIn('newbie');
        $res = $c->get('/admin/index.php');
        $this->assertSame(302, $res->getStatusCode());
        $this->assertStringContainsString('step=change-password', $res->getHeaderLine('Location'));
        $page = (string)$c->get($res->getHeaderLine('Location'))->getBody();
        $token = $this->csrfFrom($page);
        $res = $c->post('/admin/login.php?step=change-password', ['form_params' => [
            'csrf_token' => $token, 'step' => 'change-password', 'new_password' => 'brand-new-pass', 'confirm_password' => 'brand-new-pass', 'next' => '/admin/index.php',
        ]]);
        $this->assertSame(303, $res->getStatusCode(), (string)$res->getBody());
        $this->assertSame(200, $c->get('/admin/index.php')->getStatusCode());
    }

    public function testSkinsPreviewSettingsAndSignOut(): void
    {
        [$c] = $this->signIn();
        foreach (['hey', 'ledger', 'brutalist', 'obsidian'] as $skin) {
            $html = (string)$c->get('/admin/index.php?preview_skin=' . $skin)->getBody();
            $this->assertStringContainsString('data-skin-comp="' . $skin . '"', $html);
            $this->assertStringContainsString('/assets/skins/' . $skin . '.css?v=1', $html);
            $this->assertStringContainsString('/assets/fonts/' . $skin . '.css?v=1', $html);
            foreach (['hey', 'ledger', 'brutalist', 'obsidian'] as $other) {
                if ($other !== $skin) {
                    $this->assertStringNotContainsString('/assets/fonts/' . $other . '.css', $html, "only $skin fonts load");
                }
            }
        }
        foreach (['/assets/css/sheets.css', '/assets/js/shell.js', '/assets/skins/obsidian.css', '/assets/fonts/hey.css', '/assets/vendor/bootstrap/5.3.3/bootstrap.bundle.min.js'] as $asset) {
            $this->assertSame(200, $c->get($asset)->getStatusCode(), $asset);
        }
        $wb = (string)$c->get('/admin/workbook.php?id=' . $this->seed['live'])->getBody();
        $this->assertStringContainsString('data-sheet-mode="grid"', $wb);
        $settings = $c->get('/admin/settings.php?tab=share');
        $this->assertSame(200, $settings->getStatusCode());
        $this->assertStringContainsString('/share.php?token=' . $this->seed['token'], (string)$settings->getBody());

        $token = $this->csrfFrom((string)$settings->getBody());
        $res = $c->post('/admin/logout.php', ['form_params' => ['csrf_token' => $token]]);
        $this->assertSame(303, $res->getStatusCode());
        $res = $c->get('/admin/index.php');
        $this->assertSame(302, $res->getStatusCode(), 'signed out');
    }

    public function testShareStaysUnskinnedAndRestoreApiStillWorks(): void
    {
        $c = $this->client();
        $html = (string)$c->get('/share.php?token=' . $this->seed['token'])->getBody();
        $this->assertStringContainsString('Budget 2027', $html);
        $this->assertStringNotContainsString('data-skin-comp', $html);
        $this->assertStringNotContainsString('/assets/skins/', $html);

        $res = $c->post('/api/restore-workbook.php', ['json' => ['id' => $this->seed['gone']], 'headers' => ['X-API-Key' => $this->seed['key']]]);
        $this->assertSame(200, $res->getStatusCode(), (string)$res->getBody());
        $body = json_decode((string)$res->getBody(), true);
        $this->assertNull($body['workbook']['trashed_at']);
    }
}
