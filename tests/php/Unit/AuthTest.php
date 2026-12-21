<?php
declare(strict_types=1);

namespace SanctumSheets\Tests\Unit;

use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use SanctumSheets\Tests\TestCase;

final class AuthTest extends TestCase
{
    private PDO $db;

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['__sheets_test_mode'] = true;
        $_SESSION = [];
        $_SERVER = ['REQUEST_METHOD' => 'GET'];
        $_GET = [];
        $_POST = [];
        unset($GLOBALS['__sheets_raw_body']);
        require_once __DIR__ . '/../../../public/includes/api_auth.php';
        $this->db = $this->memDb();
        $GLOBALS['__sheets_db'] = $this->db;
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__sheets_test_mode'], $GLOBALS['__sheets_raw_body']);
        $_SESSION = [];
        $_SERVER = [];
        $_GET = [];
        $_POST = [];
        parent::tearDown();
    }

    private function human(string $name = 'alice', array $extra = []): array
    {
        return sheetsCreateUser(array_merge([
            'username' => $name, 'email' => "$name@example.com", 'password' => 'password-123',
        ], $extra), $this->db);
    }

    /** @return \SheetsApiResponse */
    private function capture(callable $fn): \SheetsApiResponse
    {
        try {
            $fn();
        } catch (\SheetsApiResponse $r) {
            return $r;
        }
        $this->fail('expected an API response');
    }

    // ------------------------------------------------------------ users

    public function testCreateHumanUserDefaultsAndNoSecrets(): void
    {
        $u = $this->human('alice', ['skin_slug' => 'hey', 'display_name' => 'Alice A']);
        $this->assertSame('member', $u['role']);
        $this->assertSame('human', $u['account_type']);
        $this->assertSame('active', $u['status']);
        $this->assertTrue($u['is_active']);
        $this->assertFalse($u['must_change_password']);
        $this->assertSame('hey', $u['skin_slug']);
        $this->assertSame('Alice A', $u['display_name']);
        $this->assertArrayNotHasKey('password_hash', $u);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM agent_policies')->fetchColumn());
        $this->assertSame('bob', $this->human('bob')['display_name'], 'display_name defaults to username');
    }

    public function testCreateAgentAccountCannotSessionLogin(): void
    {
        $a = sheetsCreateUser(['username' => 'bot', 'email' => 'bot@example.com', 'account_type' => 'agent'], $this->db);
        $this->assertSame('agent', $a['account_type']);
        $pol = $this->db->query('SELECT workbook_id, level FROM agent_policies WHERE agent_user_id = ' . (int)$a['id'])->fetch(PDO::FETCH_ASSOC);
        $this->assertNotFalse($pol);
        $this->assertNull($pol['workbook_id']);
        $this->assertSame('propose', $pol['level']);
        // Agents may omit a password (random unusable one is set) and cannot log in with a session.
        $this->assertNull(sheetsLogin('bot', 'anything-at-all', $this->db));
    }

    #[DataProvider('invalidCreates')]
    public function testCreateValidation(array $data, string $needle): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($needle);
        sheetsCreateUser(array_merge(['username' => 'ok-user', 'email' => 'ok@example.com', 'password' => 'password-123'], $data), $this->db);
    }

    public static function invalidCreates(): array
    {
        return [
            'username' => [['username' => 'a'], 'username'],
            'email' => [['email' => 'nope'], 'email'],
            'role' => [['role' => 'root'], 'role'],
            'type' => [['account_type' => 'robot'], 'account_type'],
            'agent admin' => [['account_type' => 'agent', 'role' => 'admin'], 'Agent accounts'],
            'tz' => [['timezone' => 'Mars/Base'], 'timezone'],
            'skin' => [['skin_slug' => 'Bad Skin!'], 'skin_slug'],
            'short pw' => [['password' => 'short'], 'Password'],
            'missing pw' => [['password' => ''], 'Password'],
        ];
    }

    public function testDuplicateUsernameOrEmailRejectedCaseInsensitively(): void
    {
        $this->human('alice');
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('already exists');
        sheetsCreateUser(['username' => 'ALICE', 'email' => 'other@example.com', 'password' => 'password-123'], $this->db);
    }

    public function testCreateUserRollsBackOnFailureAndHonoursOuterTransaction(): void
    {
        $this->db->exec("CREATE TRIGGER boom BEFORE INSERT ON users WHEN NEW.username LIKE 'bot%' BEGIN SELECT RAISE(ABORT, 'boom'); END");
        try {
            sheetsCreateUser(['username' => 'bot', 'email' => 'bot@example.com', 'account_type' => 'agent'], $this->db);
            $this->fail('expected failure');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('boom', $e->getMessage());
        }
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM users')->fetchColumn());

        // Inside a caller's transaction we neither begin, commit nor roll back.
        $this->db->beginTransaction();
        try {
            sheetsCreateUser(['username' => 'bot2', 'email' => 'bot2@example.com', 'account_type' => 'agent'], $this->db);
            $this->fail('expected failure');
        } catch (\Throwable) {
        }
        $this->assertTrue($this->db->inTransaction());
        $this->db->rollBack();
        $this->db->exec('DROP TRIGGER boom');
        $this->db->beginTransaction();
        $u = $this->human('inner');
        $this->db->commit();
        $this->assertSame('inner', $u['username']);
    }

    public function testGetListAndFilterUsers(): void
    {
        $a = $this->human('alice');
        $b = sheetsCreateUser(['username' => 'bot', 'email' => 'bot@example.com', 'account_type' => 'agent'], $this->db);
        $this->assertNull(sheetsGetUserById(999, $this->db));
        $this->assertSame('alice', sheetsGetUserById($a['id'], $this->db)['username']);
        $this->assertCount(2, sheetsListUsers([], $this->db));
        $this->assertSame([$b['id']], array_column(sheetsListUsers(['account_type' => 'agent'], $this->db), 'id'));
        sheetsUpdateUser($b['id'], ['status' => 'disabled'], $this->db);
        $this->assertCount(1, sheetsListUsers([], $this->db));
        $this->assertCount(2, sheetsListUsers(['include_disabled' => true], $this->db));
    }

    public function testUpdateUserFields(): void
    {
        $u = $this->human('alice');
        $this->human('bob');
        $this->assertNull(sheetsUpdateUser(999, ['role' => 'admin'], $this->db));
        $same = sheetsUpdateUser($u['id'], [], $this->db);
        $this->assertSame($u['updated_at'], $same['updated_at']);

        $n = sheetsUpdateUser($u['id'], [
            'email' => 'new@example.com', 'display_name' => 'New Name', 'password' => 'another-pass-1',
            'role' => 'admin', 'timezone' => 'America/Chicago', 'skin_slug' => 'dark',
            'status' => 'disabled', 'must_change_password' => true,
        ], $this->db);
        $this->assertSame('new@example.com', $n['email']);
        $this->assertSame('New Name', $n['display_name']);
        $this->assertSame('admin', $n['role']);
        $this->assertSame('America/Chicago', $n['timezone']);
        $this->assertSame('dark', $n['skin_slug']);
        $this->assertFalse($n['is_active']);
        $this->assertTrue($n['must_change_password']);
        $this->assertNull(sheetsLogin('alice', 'another-pass-1', $this->db), 'disabled users cannot log in');

        $n = sheetsUpdateUser($u['id'], ['skin_slug' => null, 'status' => 'active', 'must_change_password' => 'false'], $this->db);
        $this->assertNull($n['skin_slug']);
        $this->assertFalse($n['must_change_password']);
        $this->assertSame('alice', sheetsLogin('new@example.com', 'another-pass-1', $this->db)['username']);
    }

    #[DataProvider('invalidUpdates')]
    public function testUpdateValidation(array $fields): void
    {
        $u = $this->human('alice');
        $this->human('bob');
        $this->expectException(InvalidArgumentException::class);
        sheetsUpdateUser($u['id'], $fields, $this->db);
    }

    public static function invalidUpdates(): array
    {
        return [
            'email' => [['email' => 'bad']],
            'dup email' => [['email' => 'bob@example.com']],
            'display' => [['display_name' => '  ']],
            'pw' => [['password' => 'short']],
            'role' => [['role' => 'king']],
            'tz' => [['timezone' => 'Nope/Nope']],
            'tz type' => [['timezone' => 5]],
            'skin' => [['skin_slug' => 'BAD SLUG']],
            'skin type' => [['skin_slug' => 5]],
            'status' => [['status' => 'gone']],
        ];
    }

    public function testAgentCannotBePromotedToAdmin(): void
    {
        $b = sheetsCreateUser(['username' => 'bot', 'email' => 'bot@example.com', 'account_type' => 'agent'], $this->db);
        $this->expectException(InvalidArgumentException::class);
        sheetsUpdateUser($b['id'], ['role' => 'admin'], $this->db);
    }

    // ------------------------------------------------- password/session

    public function testVerifyPasswordAndLoginLogout(): void
    {
        $this->human('alice');
        $this->assertNull(sheetsVerifyPassword('nobody', 'password-123', $this->db));
        $this->assertNull(sheetsVerifyPassword('alice', 'wrong-password', $this->db));
        $this->assertSame('alice', sheetsVerifyPassword('ALICE@example.com', 'password-123', $this->db)['username']);

        $this->assertNull(sheetsCurrentUser($this->db));
        $this->assertNull(sheetsLogin('alice', 'bad', $this->db));
        $token = sheetsCsrfToken();
        $user = sheetsLogin('alice', 'password-123', $this->db);
        $this->assertSame('alice', $user['username']);
        $this->assertNotSame($token, sheetsCsrfToken(), 'csrf token rotates on login');
        $this->assertSame('alice', sheetsCurrentUser($this->db)['username']);

        sheetsLogout();
        $this->assertNull(sheetsCurrentUser($this->db));
        $this->assertSame([], $_SESSION);
    }

    public function testCurrentUserDropsStaleSessions(): void
    {
        $u = $this->human('alice');
        $_SESSION['sheets_user_id'] = 4242;
        $this->assertNull(sheetsCurrentUser($this->db));
        $this->assertArrayNotHasKey('sheets_user_id', $_SESSION);

        sheetsLogin('alice', 'password-123', $this->db);
        sheetsUpdateUser($u['id'], ['status' => 'disabled'], $this->db);
        $this->assertNull(sheetsCurrentUser($this->db));
        $_SESSION['sheets_user_id'] = (string)$u['id'];
        $this->assertNull(sheetsCurrentUser($this->db));
    }

    public function testRequireSession(): void
    {
        $r = $this->capture(fn () => sheetsRequireSession($this->db));
        $this->assertSame(401, $r->status);
        $this->assertSame('auth.required', $r->body['error_object']['code']);
        $this->human('alice');
        sheetsLogin('alice', 'password-123', $this->db);
        $this->assertSame('alice', sheetsRequireSession($this->db)['username']);
    }

    public function testHttpsDetection(): void
    {
        $_SERVER = [];
        $this->assertFalse(sheetsIsHttps());
        $_SERVER['HTTPS'] = 'off';
        $this->assertFalse(sheetsIsHttps());
        $_SERVER['HTTPS'] = 'on';
        $this->assertTrue(sheetsIsHttps());
        $_SERVER = ['HTTP_X_FORWARDED_PROTO' => 'HTTPS'];
        $this->assertTrue(sheetsIsHttps());
    }

    // ---------------------------------------------------------- API keys

    public function testApiKeyLifecycle(): void
    {
        $u = $this->human('alice');
        $k = sheetsCreateApiKey($u['id'], ' ci ', ['read', 'read', 'write'], 'standard', $this->db);
        $this->assertMatchesRegularExpression('/^sht_[0-9a-f]{48}$/', $k['api_key']);
        $this->assertSame(['read', 'write'], $k['scopes']);
        $this->assertSame('ci', $k['name']);
        $this->assertSame(substr($k['api_key'], 0, 12), $k['key_prefix']);

        $stored = $this->db->query('SELECT key_hash FROM api_keys')->fetchColumn();
        $this->assertSame(hash('sha256', $k['api_key']), $stored);
        $this->assertStringNotContainsString($k['api_key'], json_encode(sheetsListApiKeys(null, true, $this->db)));

        $res = sheetsResolveApiKey($k['api_key'], $this->db);
        $this->assertSame($u['id'], $res['id']);
        $this->assertSame($k['id'], $res['api_key_id']);
        $this->assertSame('standard', $res['api_key_kind']);
        $this->assertSame(['read', 'write'], $res['api_key_scopes']);
        $this->assertNotNull(sheetsListApiKeys($u['id'], false, $this->db)[0]['last_used_at']);

        $this->assertNull(sheetsResolveApiKey('garbage', $this->db));
        $this->assertNull(sheetsResolveApiKey('sht_' . str_repeat('0', 48), $this->db));

        $this->assertFalse(sheetsRevokeApiKey(9999, $u['id'], $this->db));
        $this->assertTrue(sheetsRevokeApiKey($k['id'], $u['id'], $this->db));
        $this->assertFalse(sheetsRevokeApiKey($k['id'], $u['id'], $this->db));
        $this->assertNull(sheetsResolveApiKey($k['api_key'], $this->db));
        $this->assertNotNull(sheetsListApiKeys($u['id'], false, $this->db)[0]['revoked_at']);
    }

    public function testApiKeyValidationAndOwnerDisabled(): void
    {
        $u = $this->human('alice');
        foreach ([
            fn () => sheetsCreateApiKey($u['id'], 'x', [], 'weird', $this->db),
            fn () => sheetsCreateApiKey(999, 'x', [], 'standard', $this->db),
            fn () => sheetsCreateApiKey($u['id'], '  ', [], 'standard', $this->db),
        ] as $fn) {
            try {
                $fn();
                $this->fail('expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $k = sheetsCreateApiKey($u['id'], 'x', [], 'standard', $this->db);
        sheetsUpdateUser($u['id'], ['status' => 'disabled'], $this->db);
        $this->assertNull(sheetsResolveApiKey($k['api_key'], $this->db));
        $this->db->exec('UPDATE api_keys SET scopes_json = "oops"');
        sheetsUpdateUser($u['id'], ['status' => 'active'], $this->db);
        $this->assertSame([], sheetsResolveApiKey($k['api_key'], $this->db)['api_key_scopes']);
        $this->assertSame([], sheetsListApiKeys($u['id'], false, $this->db)[0]['scopes']);
    }

    public function testRevokePermissions(): void
    {
        $admin = $this->human('admin1', ['role' => 'admin']);
        $alice = $this->human('alice');
        $bob = $this->human('bob');
        $bot = sheetsCreateUser(['username' => 'bot', 'email' => 'bot@example.com', 'account_type' => 'agent'], $this->db);
        $k = sheetsCreateApiKey($alice['id'], 'a', [], 'standard', $this->db);

        $this->assertFalse(sheetsRevokeApiKey($k['id'], $bob['id'], $this->db), 'non-owner member');
        $this->assertFalse(sheetsRevokeApiKey($k['id'], 9999, $this->db), 'unknown actor');
        $this->assertFalse(sheetsRevokeApiKey($k['id'], $bot['id'], $this->db), 'agent actor');
        $this->assertTrue(sheetsRevokeApiKey($k['id'], $admin['id'], $this->db), 'admin');

        $k2 = sheetsCreateApiKey($alice['id'], 'b', [], 'standard', $this->db);
        sheetsUpdateUser($admin['id'], ['status' => 'disabled'], $this->db);
        $this->assertFalse(sheetsRevokeApiKey($k2['id'], $admin['id'], $this->db), 'disabled admin');
    }

    public function testCompanionKeyIsHiddenAndEnsureIsIdempotent(): void
    {
        $u = $this->human('alice');
        $std = sheetsCreateApiKey($u['id'], 'std', [], 'standard', $this->db);
        $first = sheetsEnsureHiddenCompanionKey($u['id'], $this->db);
        $this->assertSame('companion_bridge', $first['key_kind']);
        $this->assertArrayHasKey('api_key', $first);
        $this->assertStringContainsString(SHEETS_COMPANION_NAME, $first['name']);

        $again = sheetsEnsureHiddenCompanionKey($u['id'], $this->db);
        $this->assertSame($first['id'], $again['id']);
        $this->assertArrayNotHasKey('api_key', $again);

        $visible = sheetsListApiKeys($u['id'], false, $this->db);
        $this->assertSame([$std['id']], array_column($visible, 'id'));
        $all = sheetsListApiKeys($u['id'], true, $this->db);
        $this->assertCount(2, $all);
        $this->assertSame('companion_bridge', sheetsResolveApiKey($first['api_key'], $this->db)['api_key_kind']);

        // A revoked companion key is replaced.
        $this->db->prepare('UPDATE api_keys SET revoked_at = :t WHERE id = :id')->execute([':t' => 'x', ':id' => $first['id']]);
        $this->assertNotSame($first['id'], sheetsEnsureHiddenCompanionKey($u['id'], $this->db)['id']);
        // Other keys on the same user don't count.
        $this->assertSame($std['id'], sheetsListApiKeys($u['id'], false, $this->db)[0]['id']);
    }

    // -------------------------------------------------------------- CSRF

    public function testCsrfTokenAndVerify(): void
    {
        $t = sheetsCsrfToken();
        $this->assertSame(64, strlen($t));
        $this->assertSame($t, sheetsCsrfToken());
        $this->assertTrue(sheetsVerifyCsrf($t));
        $this->assertFalse(sheetsVerifyCsrf(null));
        $this->assertFalse(sheetsVerifyCsrf(''));
        $this->assertFalse(sheetsVerifyCsrf('nope'));
        $_SESSION['sheets_csrf'] = '';
        $this->assertNotSame('', sheetsCsrfToken());
    }

    public function testRequireCsrfSources(): void
    {
        $t = sheetsCsrfToken();
        $r = $this->capture('sheetsRequireCsrf');
        $this->assertSame(403, $r->status);
        $this->assertSame('auth.csrf_invalid', $r->body['error_object']['code']);

        $_SERVER['HTTP_X_CSRF_TOKEN'] = 'wrong';
        $this->assertSame(403, $this->capture('sheetsRequireCsrf')->status);
        $_SERVER['HTTP_X_CSRF_TOKEN'] = " $t ";
        sheetsRequireCsrf();
        unset($_SERVER['HTTP_X_CSRF_TOKEN']);
        $_POST['csrf_token'] = $t;
        sheetsRequireCsrf();
        $_POST['csrf_token'] = ['array'];
        $this->assertSame(403, $this->capture('sheetsRequireCsrf')->status);
    }

    // ------------------------------------------------------------- audit

    public function testAuditLogRecordAndList(): void
    {
        $u = $this->human('alice');
        $_SERVER['REMOTE_ADDR'] = '10.0.0.9';
        $id = sheetsAuditLog($u['id'], 'x.one', 'thing', 5, ['k' => 'v'], null, $this->db);
        sheetsAuditLog(null, 'x.two', 'other', null, [], '1.2.3.4', $this->db);
        sheetsAuditLog($u['id'], 'x.three', 'thing', 6, [], null, $this->db);
        $this->assertGreaterThan(0, $id);

        $all = sheetsListAuditLogs([], $this->db);
        $this->assertSame(['x.three', 'x.two', 'x.one'], array_column($all, 'action'));
        $this->assertSame('1.2.3.4', $all[1]['ip_address']);
        $this->assertNull($all[1]['actor_user_id']);
        $this->assertNull($all[1]['entity_id']);
        $this->assertSame(['k' => 'v'], $all[2]['details']);
        $this->assertSame('10.0.0.9', $all[2]['ip_address']);
        $this->assertSame(5, $all[2]['entity_id']);

        $this->assertCount(2, sheetsListAuditLogs(['actor_user_id' => $u['id']], $this->db));
        $this->assertCount(1, sheetsListAuditLogs(['action' => 'x.one'], $this->db));
        $this->assertCount(2, sheetsListAuditLogs(['entity_type' => 'thing'], $this->db));
        $this->assertCount(1, sheetsListAuditLogs(['entity_id' => 6], $this->db));
        $this->assertCount(2, sheetsListAuditLogs(['actor_user_id' => '', 'limit' => 2], $this->db));
        $this->assertSame(['x.one'], array_column(sheetsListAuditLogs(['limit' => 1, 'offset' => 2], $this->db), 'action'));
        $this->assertCount(1, sheetsListAuditLogs(['limit' => 0], $this->db));
        $this->assertCount(3, sheetsListAuditLogs(['limit' => 'abc', 'offset' => -4], $this->db));
        $this->db->exec("UPDATE audit_logs SET details_json = 'garbage'");
        $this->assertSame([], sheetsListAuditLogs([], $this->db)[0]['details']);
    }

    // ----------------------------------------------------------- api_auth

    public function testEnvelopeHelpers(): void
    {
        $r = $this->capture(fn () => sheetsApiSuccess(['a' => 1], ['count' => 1], 201));
        $this->assertSame(201, $r->status);
        $this->assertTrue($r->body['success']);
        $this->assertSame(1, $r->body['a']);
        $this->assertSame(['a' => 1], $r->body['data']);
        $this->assertSame(['count' => 1], $r->body['meta']);

        $r = $this->capture(fn () => sheetsApiSuccess());
        $this->assertArrayNotHasKey('meta', $r->body);

        $r = $this->capture(fn () => sheetsApiError('x.y', 'Nope', 418, ['f' => 1], ['extra' => true]));
        $this->assertSame(418, $r->status);
        $this->assertFalse($r->body['success']);
        $this->assertSame('x.y', $r->body['error_object']['code']);
        $this->assertTrue($r->body['extra']);
    }

    public function testReadJsonBodyAndRequestInput(): void
    {
        $GLOBALS['__sheets_raw_body'] = '';
        $this->assertSame([], sheetsReadJsonBody());
        $GLOBALS['__sheets_raw_body'] = '{"a":1}';
        $this->assertSame(['a' => 1], sheetsReadJsonBody());
        $this->assertSame(['a' => 1], sheetsRequestInput());
        $GLOBALS['__sheets_raw_body'] = 'not json';
        $this->assertNull(sheetsReadJsonBody());
        $r = $this->capture('sheetsRequestInput');
        $this->assertSame('request.invalid_json', $r->body['error_object']['code']);
        $_POST = ['f' => 'v'];
        $this->assertSame([], sheetsReadJsonBody());
        $this->assertSame(['f' => 'v'], sheetsRequestInput());
        unset($GLOBALS['__sheets_raw_body']);
        $this->assertSame(['f' => 'v'], sheetsRequestInput(), 'php://input is empty under CLI');
    }

    public function testRequireMethod(): void
    {
        sheetsRequireMethod('GET');
        unset($_SERVER['REQUEST_METHOD']);
        sheetsRequireMethod('GET', 'POST');
        $_SERVER['REQUEST_METHOD'] = 'delete';
        $this->assertSame(405, $this->capture(fn () => sheetsRequireMethod('GET', 'POST'))->status);
    }

    public function testApiKeyHeaderExtraction(): void
    {
        $this->assertNull(sheetsGetApiKeyFromRequest());
        $_SERVER['HTTP_X_API_KEY'] = ' abc ';
        $this->assertSame('abc', sheetsGetApiKeyFromRequest());
        unset($_SERVER['HTTP_X_API_KEY']);
        $_SERVER['HTTP_AUTHORIZATION'] = 'bearer tok123';
        $this->assertSame('tok123', sheetsGetApiKeyFromRequest());
        $_SERVER['HTTP_AUTHORIZATION'] = 'Basic zzz';
        $this->assertNull(sheetsGetApiKeyFromRequest());
        $_GET['api_key'] = 'x';
        $this->assertSame('auth.query_key_rejected', $this->capture('sheetsGetApiKeyFromRequest')->body['error_object']['code']);
    }

    public function testRequireApiAuthViaKeyHeaderAndBearer(): void
    {
        $u = $this->human('alice');
        $k = sheetsCreateApiKey($u['id'], 'k', ['s'], 'standard', $this->db);

        $_SERVER['HTTP_X_API_KEY'] = $k['api_key'];
        $a = sheetsRequireApiAuth();
        $this->assertSame('api_key', $a['auth_method']);
        $this->assertSame($u['id'], $a['id']);
        unset($_SERVER['HTTP_X_API_KEY']);

        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $k['api_key'];
        $_SERVER['REQUEST_METHOD'] = 'POST'; // keys do not need CSRF
        $this->assertSame('api_key', sheetsRequireApiAuth()['auth_method']);

        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer sht_' . str_repeat('1', 48);
        $r = $this->capture('sheetsRequireApiAuth');
        $this->assertSame(401, $r->status);
        $this->assertSame('auth.invalid_api_key', $r->body['error_object']['code']);
    }

    public function testRequireApiAuthViaSessionAndCsrf(): void
    {
        $r = $this->capture('sheetsRequireApiAuth');
        $this->assertSame('auth.required', $r->body['error_object']['code']);

        $this->human('alice');
        sheetsLogin('alice', 'password-123', $this->db);
        $a = sheetsRequireApiAuth();
        $this->assertSame('session', $a['auth_method']);
        $this->assertSame([], $a['api_key_scopes']);

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $this->assertSame('auth.csrf_invalid', $this->capture('sheetsRequireApiAuth')->body['error_object']['code']);
        $this->assertSame('session', sheetsRequireApiAuth(false)['auth_method']);
        $_SERVER['HTTP_X_CSRF_TOKEN'] = sheetsCsrfToken();
        $this->assertSame('session', sheetsRequireApiAuth()['auth_method']);
    }

    public function testRoleGuards(): void
    {
        $admin = $this->human('admin1', ['role' => 'admin']);
        sheetsRequireAdmin($admin);
        sheetsRequireHuman($admin);
        $bot = sheetsCreateUser(['username' => 'bot', 'email' => 'bot@example.com', 'account_type' => 'agent'], $this->db);
        $member = $this->human('mem');
        $this->assertSame(403, $this->capture(fn () => sheetsRequireAdmin($member))->status);
        $this->assertSame(403, $this->capture(fn () => sheetsRequireAdmin(['role' => 'admin', 'account_type' => 'agent']))->status);
        $r = $this->capture(fn () => sheetsRequireHuman($bot));
        $this->assertSame('auth.human_required', $r->body['error_object']['code']);
    }
}
