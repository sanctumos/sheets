<?php
declare(strict_types=1);

namespace SanctumSheets\Tests\Unit;

use PDO;
use SanctumSheets\Tests\TestCase;
use SheetsApiResponse;
use SheetsCompanionException;

/** P5-4: companion bridge DB, threads, §2.3 context handoff, poll/ack/reply, hidden keys and fail-closed auth. */
final class CompanionBridgeTest extends TestCase
{
    private const KEYS = ['page', 'workbook_id', 'workbook_version', 'table_id', 'row_id', 'column_id', 'filter_active', 'focused_proposal_id'];
    private const SECRET = 'TOP SECRET CELL 4471';

    private PDO $db;
    private PDO $cdb;
    private array $alice;
    private array $bob;
    private array $bot;
    /** @var array{workbook:array,table:array,column:array,row:array} */
    private array $wb;

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['__sheets_test_mode'] = true;
        $GLOBALS['__sheets_companion_enabled'] = true;
        $_SERVER = ['REQUEST_METHOD' => 'GET'];
        $_GET = $_POST = $_SESSION = [];
        putenv('SHEETS_COMPANION_DB_PATH=' . $this->tmpDir . '/companion_bridge.db');
        putenv('SHEETS_COMPANION_POLL_KEY=poll-secret-123');
        require_once __DIR__ . '/../../../public/includes/companion_bridge.php';
        require_once __DIR__ . '/../../../public/includes/proposals.php';
        $this->db = $this->memDb();
        $GLOBALS['__sheets_db'] = $this->db;
        $this->cdb = sheetsCompanionDb();
        $this->alice = sheetsCreateUser(['username' => 'alice', 'email' => 'a@example.com', 'password' => 'password-123'], $this->db);
        $this->bob = sheetsCreateUser(['username' => 'bob', 'email' => 'b@example.com', 'password' => 'password-123'], $this->db);
        $this->bot = sheetsCreateUser(['username' => 'bot', 'email' => 'bot@example.com', 'account_type' => 'agent'], $this->db);
        $this->wb = sheetsCreateWorkbookForUi($this->alice['id'], 'Budget 2027', $this->db);
        sheetsUpdateRow($this->wb['row']['id'], ['expected_version' => $this->wb['row']['version'], 'cells' => [$this->wb['column']['id'] => self::SECRET]], $this->alice['id'], $this->db);
    }

    protected function tearDown(): void
    {
        sheetsCompanionResetDb();
        putenv('SHEETS_COMPANION_DB_PATH');
        putenv('SHEETS_COMPANION_POLL_KEY');
        unset($GLOBALS['__sheets_test_mode'], $GLOBALS['__sheets_companion_enabled'], $GLOBALS['__sheets_companion_name'],
            $GLOBALS['__sheets_raw_body'], $GLOBALS['__sheets_db']);
        $_SERVER = $_GET = $_SESSION = [];
        foreach (glob($this->tmpDir . '/companion_bridge.db*') ?: [] as $f) {
            @unlink($f);
        }
        parent::tearDown();
    }

    private function capture(callable $fn): SheetsApiResponse
    {
        try {
            try {
                $fn();
            } catch (SheetsApiResponse $r) {
                return $r;
            } catch (\Throwable $e) {
                sheetsCompanionApiHandleException($e);
            }
        } catch (SheetsApiResponse $r) {
            return $r;
        }
        $this->fail('expected an API response');
    }

    private function asSession(array $user, string $method = 'GET', bool $csrf = true): void
    {
        $_SESSION = ['sheets_user_id' => $user['id']];
        $_SERVER = ['REQUEST_METHOD' => $method];
        if ($csrf) {
            $_SERVER['HTTP_X_CSRF_TOKEN'] = sheetsCsrfToken();
        }
    }

    private function asBearer(string $token, string $method = 'GET'): void
    {
        $_SESSION = [];
        $_SERVER = ['REQUEST_METHOD' => $method, 'HTTP_AUTHORIZATION' => 'Bearer ' . $token];
    }

    private function json(array $body): void
    {
        $GLOBALS['__sheets_raw_body'] = json_encode($body);
    }

    /** A context as the workbook page emits it, plus junk a client might try to smuggle. */
    private function wbContext(array $extra = []): array
    {
        return $extra + [
            'page' => 'workbook', 'workbook_id' => (string)$this->wb['workbook']['id'], 'workbook_version' => 999,
            'table_id' => $this->wb['table']['id'], 'row_id' => $this->wb['row']['id'], 'column_id' => $this->wb['column']['id'],
            'filter_active' => true, 'focused_proposal_id' => null,
            'cell' => self::SECRET, 'value' => self::SECRET, 'a1' => 'A1', 'column_name' => 'Name', 'filter' => 'Name~secret',
        ];
    }

    // ------------------------------------------------------------ DB + config

    public function testDefaultsAndConfig(): void
    {
        $this->assertSame('', SHEETS_COMPANION_POLL_KEY, 'no poll key ships');
        $this->assertStringEndsWith('/db/companion_bridge.db', SHEETS_COMPANION_DB_PATH);
        $this->assertNotSame(SHEETS_DB_PATH, SHEETS_COMPANION_DB_PATH, 'a separate SQLite file');
        $this->assertSame($this->tmpDir . '/companion_bridge.db', sheetsCompanionDbPath());
        putenv('SHEETS_COMPANION_DB_PATH');
        $this->assertSame(SHEETS_COMPANION_DB_PATH, sheetsCompanionDbPath());
    }

    public function testDbBootstrapIsWalAndIdempotent(): void
    {
        $path = $this->tmpDir . '/boot.db';
        $db = sheetsCompanionOpenDb($path);
        $this->assertSame('wal', strtolower((string)$db->query('PRAGMA journal_mode')->fetchColumn()));
        $db->prepare("INSERT INTO companion_threads (id, user_id, created_at, updated_at) VALUES ('t', 1, 'n', 'n')")->execute();
        $again = sheetsCompanionOpenDb($path);
        $this->assertSame(1, (int)$again->query('SELECT COUNT(*) FROM companion_threads')->fetchColumn());
        $tables = $again->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
        foreach (['companion_threads', 'companion_messages', 'companion_cursors', 'companion_tokens', 'companion_rate'] as $t) {
            $this->assertContains($t, $tables);
        }
        $nested = sheetsCompanionOpenDb($this->tmpDir . '/sub/dir/n.db');
        $this->assertInstanceOf(PDO::class, $nested);
        foreach (glob($this->tmpDir . '/sub/dir/n.db*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->tmpDir . '/sub/dir');
        @rmdir($this->tmpDir . '/sub');
        foreach (glob($this->tmpDir . '/boot.db*') ?: [] as $f) {
            @unlink($f);
        }
        $this->assertSame($this->cdb, sheetsCompanionDb(), 'cached');
        $sheetsTables = $this->db->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertNotContains('companion_messages', $sheetsTables, 'the bridge never touches the Sheets DB schema');
    }

    public function testPollKeySources(): void
    {
        $this->assertSame('poll-secret-123', sheetsCompanionPollKey($this->db));
        putenv('SHEETS_COMPANION_POLL_KEY');
        $this->assertNull(sheetsCompanionPollKey($this->db));
        sheetsSetSetting('companion_poll_key', ' stored-key ', $this->db);
        $this->assertSame('stored-key', sheetsCompanionPollKey($this->db));
    }

    // ------------------------------------------------------------ threads + isolation

    public function testThreadIsolationAcrossUsers(): void
    {
        $a = sheetsCompanionSendMessage($this->alice, 'hello from alice');
        $b = sheetsCompanionSendMessage($this->bob, 'hello from bob');
        $this->assertNotSame($a['thread_id'], $b['thread_id']);
        $this->assertCount(1, sheetsCompanionListThreads($this->alice['id']));
        $this->assertSame(1, sheetsCompanionListThreads($this->bob['id'])[0]['message_count']);
        foreach ([fn() => sheetsCompanionListMessages($this->bob['id'], $a['thread_id']),
                     fn() => sheetsCompanionSendMessage($this->bob, 'sneak', [], $a['thread_id'])] as $fn) {
            try {
                $fn();
                $this->fail('cross-user thread access must fail');
            } catch (\SheetsNotFoundException $e) {
                $this->assertSame('companion.thread_not_found', $e->errorCode);
            }
        }
        $this->assertCount(1, sheetsCompanionListMessages($this->alice['id'], $a['thread_id']));
    }

    public function testCreateThreadAndReuseLatest(): void
    {
        $t1 = sheetsCompanionCreateThread($this->alice['id'], '  Planning  ');
        $this->assertSame('Planning', $t1['title']);
        $this->assertSame($t1['id'], sheetsCompanionSendMessage($this->alice, 'one')['thread_id'], 'reuses the latest thread');
        $t2 = sheetsCompanionCreateThread($this->alice['id']);
        $this->assertSame($t2['id'], sheetsCompanionSendMessage($this->alice, 'two')['thread_id']);
        $this->assertCount(2, sheetsCompanionListThreads($this->alice['id']));
    }

    // ------------------------------------------------------------ §2.3 context

    public function testContextKeysAreExactlyTheLockedEightAndCarryNoCellContent(): void
    {
        $r = sheetsCompanionSendMessage($this->alice, '  What is this?  ', $this->wbContext(), null, $this->db);
        $this->assertSame('What is this?', $r['message']['body']);
        $this->assertSame('pending', $r['message']['status']);
        $this->assertSame(['id' => $this->wb['workbook']['id'], 'title' => 'Budget 2027'], $r['message']['workbook'], 'title comes from the DB');
        $this->assertArrayNotHasKey('metadata_json', $r['message']);

        $raw = json_decode((string)$this->cdb->query('SELECT metadata_json FROM companion_messages')->fetchColumn(), true);
        $this->assertSame(self::KEYS, array_keys($raw['context']));
        $live = sheetsGetWorkbook($this->wb['workbook']['id'], false, $this->db);
        $this->assertSame((int)$live['version'], $raw['context']['workbook_version'], 'version comes from the DB, not the client');
        $this->assertSame([$this->wb['table']['id'], $this->wb['row']['id'], $this->wb['column']['id'], true],
            [$raw['context']['table_id'], $raw['context']['row_id'], $raw['context']['column_id'], $raw['context']['filter_active']]);
        $dump = (string)json_encode($raw) . (string)json_encode($r);
        foreach ([self::SECRET, 'Name~secret', '"A1"', 'column_name'] as $leak) {
            $this->assertStringNotContainsString($leak, $dump, "no $leak in the handoff");
        }
    }

    public function testContextDropsUnknownTrashedForeignAndInvalidIds(): void
    {
        foreach ([0, -3, 'abc', '1e3', 999999, null, [1]] as $bad) {
            $c = sheetsCompanionNormalizeContext(['workbook_id' => $bad, 'workbook_version' => 4, 'table_id' => $this->wb['table']['id'], 'filter_active' => true], $this->db);
            $this->assertNull($c['context']['workbook_id']);
            $this->assertNull($c['context']['workbook_version']);
            $this->assertNull($c['context']['table_id'], 'nothing scoped to a dropped workbook survives');
            $this->assertFalse($c['context']['filter_active']);
            $this->assertNull($c['workbook_title']);
        }
        // Ids from another workbook are dropped one by one.
        $other = sheetsCreateWorkbookForUi($this->alice['id'], 'Other', $this->db);
        $c = sheetsCompanionNormalizeContext($this->wbContext(['row_id' => $other['row']['id'], 'column_id' => $other['column']['id']]), $this->db)['context'];
        $this->assertSame([$this->wb['table']['id'], null, null], [$c['table_id'], $c['row_id'], $c['column_id']]);
        $c = sheetsCompanionNormalizeContext($this->wbContext(['table_id' => $other['table']['id']]), $this->db)['context'];
        $this->assertSame([null, null, null], [$c['table_id'], $c['row_id'], $c['column_id']]);
        // A focused proposal must exist (and belong to the workbook when one is set).
        $p = sheetsSubmitProposal($this->bot, ['proposal_type' => 'cell_patch', 'workbook_id' => $other['workbook']['id'], 'table_id' => $other['table']['id'],
            'row_id' => $other['row']['id'], 'base_version' => $other['row']['version'], 'cells' => [$other['column']['id'] => 'x']], $this->db);
        $this->assertSame($p['id'], sheetsCompanionNormalizeContext(['page' => 'proposals', 'focused_proposal_id' => $p['id']], $this->db)['context']['focused_proposal_id']);
        $this->assertNull(sheetsCompanionNormalizeContext(['page' => 'proposals', 'focused_proposal_id' => 424242], $this->db)['context']['focused_proposal_id']);
        $this->assertNull(sheetsCompanionNormalizeContext($this->wbContext(['focused_proposal_id' => $p['id']]), $this->db)['context']['focused_proposal_id']);
        $this->assertSame($p['id'], sheetsCompanionNormalizeContext(['workbook_id' => $other['workbook']['id'], 'focused_proposal_id' => $p['id']], $this->db)['context']['focused_proposal_id']);
        // Trashed: dropped. Unknown page: null.
        sheetsTrashWorkbook($this->wb['workbook']['id'], $this->alice['id'], null, $this->db);
        $this->assertNull(sheetsCompanionNormalizeContext($this->wbContext(), $this->db)['context']['workbook_id'], 'trashed is dropped');
        $this->assertNull(sheetsCompanionNormalizeContext(['page' => 'graph'], $this->db)['context']['page']);
    }

    // ------------------------------------------------------------ validation + rate limit

    public function testMessageValidationAndSizeCap(): void
    {
        foreach ([null, '', '   ', 12, ['x']] as $bad) {
            try {
                sheetsCompanionSendMessage($this->alice, $bad);
                $this->fail('empty body must be rejected');
            } catch (\SheetsValidationException $e) {
                $this->assertSame('companion.body_required', $e->errorCode);
            }
        }
        $max = sheetsCompanionSendMessage($this->alice, str_repeat('a', 16384));
        $this->assertSame(16384, strlen($max['message']['body']));
        try {
            sheetsCompanionSendMessage($this->alice, str_repeat('a', 16385));
            $this->fail('over 16 KiB must be rejected');
        } catch (SheetsCompanionException $e) {
            $this->assertSame(413, $e->status);
            $this->assertSame('companion.message_too_long', $e->errorCode);
        }
        $this->expectException(SheetsCompanionException::class);
        sheetsCompanionSendMessage($this->alice, str_repeat('é', 8200));
    }

    public function testRateLimit(): void
    {
        sheetsCompanionRateLimit('x', 2, 60, $this->cdb, 1000);
        sheetsCompanionRateLimit('x', 2, 60, $this->cdb, 1001);
        try {
            sheetsCompanionRateLimit('x', 2, 60, $this->cdb, 1002);
            $this->fail('third hit in the window is limited');
        } catch (SheetsCompanionException $e) {
            $this->assertSame(429, $e->status);
        }
        sheetsCompanionRateLimit('x', 2, 60, $this->cdb, 1061);
        sheetsCompanionRateLimit('y', 2, 60, $this->cdb, 1002);
        for ($i = 0; $i < SHEETS_COMPANION_RATE_MAX; $i++) {
            sheetsCompanionSendMessage($this->alice, "m$i");
        }
        $this->assertSame(30, SHEETS_COMPANION_RATE_MAX);
        $r = $this->capture(fn() => sheetsCompanionSendMessage($this->alice, 'one too many'));
        $this->assertSame(429, $r->status);
        $this->assertSame('companion.rate_limited', $r->body['error_object']['code']);
    }

    public function testRateLimitRollsBackOnDbError(): void
    {
        $broken = new PDO('sqlite::memory:');
        $broken->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        try {
            sheetsCompanionRateLimit('x', 2, 60, $broken);
            $this->fail('missing table must throw');
        } catch (\PDOException) {
            $this->assertFalse($broken->inTransaction());
        }
    }

    // ------------------------------------------------------------ poll / ack / reply lifecycle

    public function testPollAckReplyLifecycle(): void
    {
        $m1 = sheetsCompanionSendMessage($this->alice, 'first', $this->wbContext(), null, $this->db);
        $m2 = sheetsCompanionSendMessage($this->bob, 'second');
        $t1 = $m1['thread_id'];

        $p = sheetsCompanionPoll(0, 20, 'poll_key', $this->db);
        $this->assertSame([$m1['message']['id'], $m2['message']['id']], array_column($p['messages'], 'message_id'));
        $first = $p['messages'][0];
        $this->assertSame('alice', $first['username']);
        $this->assertSame(self::KEYS, array_keys($first['context']));
        $this->assertSame($this->wb['workbook']['id'], $first['context']['workbook_id']);
        $this->assertSame('Budget 2027', $first['workbook_title']);
        $this->assertStringNotContainsString(self::SECRET, (string)json_encode($p), 'poll returns ids, never cell content');
        $this->assertMatchesRegularExpression(SHEETS_API_KEY_PATTERN, $first['api_key']);
        $this->assertSame($m2['message']['id'], $p['next_since_id']);
        $this->assertSame($p['next_since_id'], sheetsCompanionGetCursor($this->cdb, 'poll_key', 'polled'));

        // At-least-once: redelivered until acked; since_id and limit filter.
        $this->assertCount(2, sheetsCompanionPoll(0, 20, 'poll_key', $this->db)['messages']);
        $this->assertCount(1, sheetsCompanionPoll($m1['message']['id'], 20, 'poll_key', $this->db)['messages']);
        $this->assertCount(1, sheetsCompanionPoll(0, 1, 'poll_key', $this->db)['messages']);

        $this->assertSame(1, sheetsCompanionAck([$m1['message']['id'], 9999, 'x', -1, $m1['message']['id']]));
        $this->assertSame(0, sheetsCompanionAck([(string)$m1['message']['id']]), 'second ack is a no-op');
        $this->assertSame([$m2['message']['id']], array_column(sheetsCompanionPoll(0, 20, 'poll_key', $this->db)['messages'], 'message_id'));
        $this->assertSame($m1['message']['id'], sheetsCompanionGetCursor($this->cdb, 'poll_key', 'acked'));
        $this->assertSame(0, sheetsCompanionGetCursor($this->cdb, 'nobody', 'acked'));

        // Reply without in_reply_to answers the oldest open (here: acked) inbound message; a filed proposal surfaces.
        $reply = sheetsCompanionReply($t1, 'Sent a patch.', null, ['proposal_id' => 12]);
        $this->assertSame('out', $reply['direction']);
        $this->assertSame('delivered', $reply['status']);
        $this->assertSame($m1['message']['id'], $reply['in_reply_to_id']);
        $this->assertSame(['id' => 12], $reply['proposal']);
        $this->assertSame('replied', sheetsCompanionListMessages($this->alice['id'], $t1)[0]['status']);
        $this->assertCount(2, sheetsCompanionListMessages($this->alice['id'], $t1));
        $this->assertCount(1, sheetsCompanionListMessages($this->alice['id'], $t1, $m1['message']['id']));

        // Replying straight to a pending message also closes it.
        $r2 = sheetsCompanionReply($m2['thread_id'], 'reply to bob', $m2['message']['id']);
        $this->assertSame($m2['message']['id'], $r2['in_reply_to_id']);
        $this->assertNull($r2['proposal']);
        $this->assertSame([], sheetsCompanionPoll(0, 20, 'poll_key', $this->db)['messages']);
        $row = $this->cdb->query('SELECT acked_at, replied_at FROM companion_messages WHERE id = ' . $m2['message']['id'])->fetch(PDO::FETCH_ASSOC);
        $this->assertNotNull($row['acked_at']);
        $this->assertNotNull($row['replied_at']);

        // A reply with nothing open is standalone; a bogus proposal_id is ignored.
        $loose = sheetsCompanionReply($t1, 'unprompted', null, ['proposal_id' => 'abc']);
        $this->assertNull($loose['in_reply_to_id']);
        $this->assertNull($loose['proposal']);
        $this->assertSame(['id' => 5], sheetsCompanionReply($t1, 'str id', null, ['proposal_id' => '5'])['proposal']);
    }

    public function testReplyAndAckValidation(): void
    {
        $m = sheetsCompanionSendMessage($this->alice, 'q');
        $other = sheetsCompanionSendMessage($this->bob, 'q2');
        foreach ([fn() => sheetsCompanionReply('nope', 'x'),
                     fn() => sheetsCompanionReply($m['thread_id'], 'x', $other['message']['id'])] as $fn) {
            try {
                $fn();
                $this->fail('expected not found');
            } catch (\SheetsNotFoundException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(65536, SHEETS_COMPANION_MAX_REPLY);
        $this->assertSame('delivered', sheetsCompanionReply($m['thread_id'], str_repeat('a', SHEETS_COMPANION_MAX_REPLY))['status'], 'exactly 64 KiB is accepted');
        try {
            sheetsCompanionReply($m['thread_id'], str_repeat('a', SHEETS_COMPANION_MAX_REPLY + 1));
            $this->fail('too long');
        } catch (SheetsCompanionException $e) {
            $this->assertSame(413, $e->status);
        }
        foreach ([[], [0, 'abc'], range(1, 501)] as $bad) {
            try {
                sheetsCompanionAck($bad);
                $this->fail('invalid ids');
            } catch (\SheetsValidationException $e) {
                $this->assertSame('companion.invalid_ids', $e->errorCode);
            }
        }
        $this->expectException(\SheetsValidationException::class);
        sheetsCompanionReply($m['thread_id'], '   ');
    }

    public function testReplyRollsBackOnFailure(): void
    {
        $m = sheetsCompanionSendMessage($this->alice, 'q');
        $this->cdb->exec("CREATE TRIGGER boom BEFORE INSERT ON companion_messages WHEN NEW.direction = 'out' BEGIN SELECT RAISE(ABORT, 'boom'); END");
        try {
            sheetsCompanionReply($m['thread_id'], 'x');
            $this->fail('trigger should abort');
        } catch (\PDOException) {
            $this->assertFalse($this->cdb->inTransaction());
        }
    }

    public function testPollSkipsInactiveUsers(): void
    {
        sheetsCompanionSendMessage($this->bob, 'hi');
        $this->db->exec("UPDATE users SET status = 'disabled' WHERE username = 'bob'");
        $p = sheetsCompanionPoll(0, 20, 'poll_key', $this->db);
        $this->assertSame([], $p['messages']);
        $this->assertGreaterThan(0, $p['next_since_id'], 'cursor still advances past skipped rows');
    }

    // ------------------------------------------------------------ hidden companion_bridge keys

    public function testHiddenBridgeKeyIsolationAndStability(): void
    {
        $token = sheetsCompanionUserToken($this->alice['id'], $this->db);
        $this->assertSame($token, sheetsCompanionUserToken($this->alice['id'], $this->db), 'stable across calls');
        $this->assertNotSame($token, sheetsCompanionUserToken($this->bob['id'], $this->db));

        $this->assertSame([], sheetsListApiKeys($this->alice['id'], false, $this->db), 'hidden from the user listing');
        $all = sheetsListApiKeys($this->alice['id'], true, $this->db);
        $this->assertCount(1, $all);
        $this->assertSame('companion_bridge', $all[0]['key_kind']);
        $this->assertSame(SHEETS_COMPANION_NAME . ' bridge', $all[0]['name']);
        $this->assertStringNotContainsString($token, (string)json_encode($all));

        $this->assertStringNotContainsString($token, (string)json_encode($this->db->query('SELECT * FROM api_keys')->fetchAll(PDO::FETCH_ASSOC)), 'only the SHA-256 is stored');
        $cipher = (string)$this->cdb->query('SELECT token_ciphertext FROM companion_tokens WHERE user_id = ' . $this->alice['id'])->fetchColumn();
        $this->assertStringNotContainsString($token, $cipher, 'encrypted at rest');
        $this->assertSame($this->alice['id'], sheetsResolveApiKey($token, $this->db)['id']);
    }

    public function testBridgeKeyRotatesWhenRevokedOrSecretRotated(): void
    {
        $t1 = sheetsCompanionUserToken($this->alice['id'], $this->db);
        sheetsRevokeApiKey(sheetsResolveApiKey($t1, $this->db)['api_key_id'], $this->alice['id'], $this->db);
        $t2 = sheetsCompanionUserToken($this->alice['id'], $this->db);
        $this->assertNotSame($t1, $t2);
        $this->assertNull(sheetsResolveApiKey($t1, $this->db));
        $this->assertNotNull(sheetsResolveApiKey($t2, $this->db));

        putenv('SHEETS_COMPANION_POLL_KEY=rotated-poll-key');
        $t3 = sheetsCompanionUserToken($this->alice['id'], $this->db);
        $this->assertNotSame($t2, $t3, 'undecryptable ciphertext forces a rotation');
        $this->assertNull(sheetsResolveApiKey($t2, $this->db));
        $this->assertCount(1, array_filter(sheetsListApiKeys($this->alice['id'], true, $this->db), fn($k) => $k['revoked_at'] === null), 'one live hidden key');

        $this->assertNull(sheetsCompanionDecrypt('not base64!!', str_repeat('k', 32)));
        $this->assertNull(sheetsCompanionDecrypt(base64_encode('short'), str_repeat('k', 32)));
        $enc = sheetsCompanionEncrypt('hello', str_repeat('k', 32));
        $this->assertSame('hello', sheetsCompanionDecrypt($enc, str_repeat('k', 32)));
        $this->assertNull(sheetsCompanionDecrypt($enc, str_repeat('z', 32)));
    }

    public function testHumanBridgeTokenIsRefusedOnTheGeneralApi(): void
    {
        $_SERVER = ['REQUEST_METHOD' => 'GET', 'HTTP_X_API_KEY' => sheetsCompanionUserToken($this->alice['id'], $this->db)];
        $r = $this->capture(fn() => sheetsRequireApiAuth());
        $this->assertSame(403, $r->status, 'the companion never writes as the human');
        // The companion agent's own bridge key acts as the agent (its policy applies).
        $_SERVER = ['REQUEST_METHOD' => 'GET', 'HTTP_X_API_KEY' => sheetsCreateApiKey($this->bot['id'], 'b', [], 'companion_bridge', $this->db)['api_key']];
        $this->assertSame('bot', sheetsRequireApiAuth()['username']);
    }

    // ------------------------------------------------------------ fail-closed auth

    public function testRequireUserFailsClosed(): void
    {
        $this->asSession($this->alice);
        $this->assertSame('alice', sheetsCompanionRequireUser(false)['username']);
        $this->assertSame('session', sheetsCompanionRequireUser(false)['auth_method']);

        $_SESSION = [];
        $this->assertSame(401, $this->capture(fn() => sheetsCompanionRequireUser(false))->status);

        $this->asSession($this->alice, 'POST', false);
        $r = $this->capture(fn() => sheetsCompanionRequireUser(true));
        $this->assertSame(403, $r->status);
        $this->assertSame('auth.csrf_invalid', $r->body['error_object']['code']);
        $this->asSession($this->alice, 'POST');
        $this->assertSame('alice', sheetsCompanionRequireUser(true)['username']);

        $this->asSession($this->bot);
        $this->assertSame(403, $this->capture(fn() => sheetsCompanionRequireUser(false))->status, 'agent session');

        $this->asSession($this->alice);
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer sht_' . str_repeat('0', 48);
        $this->assertSame(401, $this->capture(fn() => sheetsCompanionRequireUser(false))->status, 'bad bearer never falls back');
        $_SERVER['HTTP_AUTHORIZATION'] = 'Basic abc';
        $this->assertSame(401, $this->capture(fn() => sheetsCompanionRequireUser(false))->status);

        $std = sheetsCreateApiKey($this->alice['id'], 'std', [], 'standard', $this->db)['api_key'];
        $this->asBearer($std);
        $this->assertSame(403, $this->capture(fn() => sheetsCompanionRequireUser(false))->status, 'standard key refused');
        $this->asBearer(sheetsCompanionUserToken($this->alice['id'], $this->db));
        $u = sheetsCompanionRequireUser(true);
        $this->assertSame('alice', $u['username']);
        $this->assertSame('companion_token', $u['auth_method']);

        $this->asBearer(sheetsCreateApiKey($this->bot['id'], 'b', [], 'companion_bridge', $this->db)['api_key']);
        $this->assertSame(403, $this->capture(fn() => sheetsCompanionRequireUser(false))->status, 'agent key is not a user token');

        $GLOBALS['__sheets_companion_enabled'] = false;
        $this->asSession($this->alice);
        $this->assertSame(503, $this->capture(fn() => sheetsCompanionRequireUser(false))->status);
    }

    public function testRequirePollerFailsClosed(): void
    {
        $_SERVER = ['REQUEST_METHOD' => 'GET'];
        $this->assertSame(401, $this->capture(fn() => sheetsCompanionRequirePoller($this->db))->status, 'no header');
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ';
        $this->assertSame(401, $this->capture(fn() => sheetsCompanionRequirePoller($this->db))->status);
        $this->asBearer('wrong-key');
        $this->assertSame(401, $this->capture(fn() => sheetsCompanionRequirePoller($this->db))->status);

        $this->asBearer('poll-secret-123');
        $this->assertSame(['kind' => 'poll_key', 'consumer' => 'poll_key'], sheetsCompanionRequirePoller($this->db));

        $this->asBearer(sheetsCompanionUserToken($this->alice['id'], $this->db));
        $this->assertSame(403, $this->capture(fn() => sheetsCompanionRequirePoller($this->db))->status, 'humans never poll');
        $this->asBearer(sheetsCreateApiKey($this->bot['id'], 'std', [], 'standard', $this->db)['api_key']);
        $this->assertSame(403, $this->capture(fn() => sheetsCompanionRequirePoller($this->db))->status);

        $agent = sheetsCreateApiKey($this->bot['id'], 'bridge', [], 'companion_bridge', $this->db);
        $this->asBearer($agent['api_key']);
        $this->assertSame(['kind' => 'agent_key', 'consumer' => 'agent:' . $this->bot['id']], sheetsCompanionRequirePoller($this->db));

        putenv('SHEETS_COMPANION_POLL_KEY');
        $this->asBearer('poll-secret-123');
        $this->assertSame(401, $this->capture(fn() => sheetsCompanionRequirePoller($this->db))->status, 'no poll key configured: closed');

        $GLOBALS['__sheets_companion_enabled'] = false;
        $this->asBearer($agent['api_key']);
        $this->assertSame(503, $this->capture(fn() => sheetsCompanionRequirePoller($this->db))->status);
    }

    // ------------------------------------------------------------ endpoint handlers (envelope)

    public function testApiHandlersRoundTrip(): void
    {
        $r = $this->capture(fn() => sheetsCompanionApiHealth());
        $this->assertSame(200, $r->status);
        $this->assertSame('ok', $r->body['status']);
        $this->assertTrue($r->body['enabled']);

        $this->asSession($this->alice, 'POST');
        $this->json(['title' => 'Chat']);
        $r = $this->capture(fn() => sheetsCompanionApiThreads());
        $this->assertSame(201, $r->status);
        $threadId = $r->body['data']['thread']['id'];

        $this->asSession($this->alice, 'POST');
        $this->json(['body' => 'hi', 'thread_id' => $threadId, 'context' => $this->wbContext()]);
        $r = $this->capture(fn() => sheetsCompanionApiMessages());
        $this->assertSame(201, $r->status);
        $this->assertSame($threadId, $r->body['data']['thread_id']);
        $msgId = $r->body['data']['message']['id'];

        $this->asSession($this->alice);
        $_GET = ['thread_id' => $threadId, 'after_id' => '0'];
        $this->assertCount(1, $this->capture(fn() => sheetsCompanionApiMessages())->body['data']['messages']);
        $_GET = [];
        $this->assertSame(400, $this->capture(fn() => sheetsCompanionApiMessages())->status);
        $this->assertCount(1, $this->capture(fn() => sheetsCompanionApiThreads())->body['data']['threads']);

        $this->asBearer(sheetsCompanionUserToken($this->alice['id'], $this->db), 'POST');
        $this->json(['message' => 'via token', 'context' => 'oops']);
        $this->assertSame(201, $this->capture(fn() => sheetsCompanionApiMessages())->status);

        $this->asBearer('poll-secret-123');
        $_GET = ['since_id' => '0', 'limit' => '0'];
        $polled = $this->capture(fn() => sheetsCompanionApiPoll())->body['data']['messages'];
        $this->assertCount(2, $polled);
        $this->assertSame(self::KEYS, array_keys($polled[0]['context']));
        $this->assertStringNotContainsString(self::SECRET, (string)json_encode($polled));

        $this->asBearer('poll-secret-123', 'POST');
        $this->json(['ids' => [$msgId]]);
        $this->assertSame(1, $this->capture(fn() => sheetsCompanionApiAck())->body['data']['acked']);
        $this->json(['message_ids' => 'nope']);
        $this->assertSame(400, $this->capture(fn() => sheetsCompanionApiAck())->status);

        $this->json(['thread_id' => $threadId, 'body' => 'answer', 'in_reply_to_id' => (string)$msgId, 'metadata' => ['proposal_id' => 3]]);
        $r = $this->capture(fn() => sheetsCompanionApiReply());
        $this->assertSame(201, $r->status);
        $this->assertSame($msgId, $r->body['data']['message']['in_reply_to_id']);
        $this->assertSame(['id' => 3], $r->body['data']['message']['proposal']);
        $this->json(['thread_id' => $threadId, 'body' => 'free', 'in_reply_to_id' => 'x', 'metadata' => 'bad']);
        $this->assertSame(201, $this->capture(fn() => sheetsCompanionApiReply())->status);
        $this->json(['body' => 'no thread']);
        $this->assertSame(404, $this->capture(fn() => sheetsCompanionApiReply())->status);
        $this->json(['thread_id' => $threadId, 'body' => str_repeat('z', SHEETS_COMPANION_MAX_REPLY + 1)]);
        $this->assertSame(413, $this->capture(fn() => sheetsCompanionApiReply())->status);

        $this->asBearer('poll-secret-123', 'POST');
        $this->assertSame(405, $this->capture(fn() => sheetsCompanionApiPoll())->status);
        $this->assertSame(405, $this->capture(fn() => sheetsCompanionApiHealth())->status);
    }

    public function testHealthReportsBrokenDb(): void
    {
        $GLOBALS['__sheets_companion_db'] = new PDO('sqlite::memory:');
        $r = $this->capture(fn() => sheetsCompanionApiHealth());
        $this->assertSame(503, $r->status);
        $this->assertSame('error', $r->body['status']);
    }
}
