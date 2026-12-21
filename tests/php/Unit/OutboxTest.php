<?php
declare(strict_types=1);

namespace SanctumSheets\Tests\Unit;

use PDO;
use SanctumSheets\Tests\TestCase;

final class OutboxTest extends TestCase
{
    private PDO $db;
    private array $admin;
    private array $member;
    private array $bot;

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['__sheets_test_mode'] = true;
        $_GET = [];
        putenv('SHEETS_ALLOW_LOCAL_WEBHOOKS');
        require_once __DIR__ . '/../../../public/includes/proposals.php';
        $this->db = $this->memDb();
        $GLOBALS['__sheets_db'] = $this->db;
        $this->admin = sheetsCreateUser(['username' => 'alice', 'email' => 'alice@example.com', 'password' => 'password-123', 'role' => 'admin'], $this->db);
        $this->member = sheetsCreateUser(['username' => 'bob', 'email' => 'bob@example.com', 'password' => 'password-123'], $this->db);
        $this->bot = sheetsCreateUser(['username' => 'scout', 'email' => 'scout@example.com', 'account_type' => 'agent'], $this->db);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__sheets_test_mode']);
        putenv('SHEETS_ALLOW_LOCAL_WEBHOOKS');
        parent::tearDown();
    }

    private function code(callable $fn): string
    {
        try {
            $fn();
        } catch (\SheetsDomainException $e) {
            return $e->errorCode;
        }
        $this->fail('expected domain exception');
    }

    public function testWorkbookWritePathsEmitEventsWithoutCells(): void
    {
        $wb = sheetsCreateWorkbook(['title' => 'Budget'], $this->admin['id'], $this->db);
        $t = sheetsCreateTable($wb['id'], ['name' => 'Lines', 'expected_version' => 1], $this->admin['id'], $this->db);
        sheetsCreateColumn($t['table']['id'], ['name' => 'Secret', 'expected_version' => 2], $this->admin['id'], $this->db);
        sheetsCreateRow($t['table']['id'], ['cells' => ['secret' => 'hunter2']], $this->admin['id'], $this->db);
        $up = sheetsUpdateWorkbook($wb['id'], ['title' => 'Budget 2027', 'expected_version' => 3], $this->admin['id'], $this->db);
        sheetsTrashWorkbook($wb['id'], $this->admin['id'], null, $this->db);
        sheetsRestoreWorkbook($wb['id'], $this->admin['id'], $this->db);

        $events = sheetsListOutboxEvents(['limit' => 200], $this->db);
        $this->assertSame(
            ['workbook.created', 'workbook.updated', 'workbook.updated', 'workbook.updated', 'workbook.trashed', 'workbook.restored'],
            array_column($events, 'event_type'),
            'row writes do not emit; structural writes emit workbook.updated'
        );
        $this->assertSame(['workbook_id' => $wb['id'], 'version' => 1, 'title' => 'Budget', 'slug' => 'budget', 'actor' => ['id' => $this->admin['id'], 'username' => 'alice']], $events[0]['payload']);
        $this->assertSame('Added table "Lines"', $events[1]['payload']['change_summary']);
        $this->assertSame($up['version'], $events[3]['payload']['version']);
        $this->assertSame('Budget 2027', $events[3]['payload']['title']);
        $this->assertSame('workbook', $events[0]['entity_type']);
        $this->assertSame($wb['id'], $events[0]['entity_id']);
        $this->assertSame($this->admin['id'], $events[0]['actor_user_id']);
        $this->assertStringNotContainsString('hunter2', (string)json_encode($events));
        $this->assertNull($events[0]['acked_at']);
    }

    public function testEventIsRolledBackWithTheChange(): void
    {
        $wb = sheetsCreateWorkbook(['title' => 'A'], $this->admin['id'], $this->db);
        $n = fn () => (int)$this->db->query('SELECT COUNT(*) FROM outbox_events')->fetchColumn();
        $before = $n();
        $this->assertSame('workbook.version_conflict', $this->code(fn () => sheetsUpdateWorkbook($wb['id'], ['title' => 'B', 'expected_version' => 9], $this->admin['id'], $this->db)));
        $this->assertSame('workbook.slug_exists', $this->code(fn () => sheetsCreateWorkbook(['title' => 'A', 'slug' => 'a'], $this->admin['id'], $this->db)));
        $this->assertSame($before, $n());
    }

    public function testListFiltersAndAckIsIdempotent(): void
    {
        $ids = [];
        foreach (['proposal.submitted', 'workbook.updated', 'proposal.submitted'] as $i => $type) {
            $ids[] = sheetsEmitOutboxEvent($this->db, $type, 'x', $i + 1, [], null);
        }
        $this->assertSame([], (array)sheetsListOutboxEvents([], $this->db)[0]['payload']);
        $this->assertNull(sheetsListOutboxEvents([], $this->db)[0]['actor_user_id']);
        $this->assertSame([$ids[1], $ids[2]], array_column(sheetsListOutboxEvents(['since_id' => $ids[0]], $this->db), 'id'));
        $this->assertSame([$ids[0], $ids[2]], array_column(sheetsListOutboxEvents(['event_type' => 'proposal.submitted'], $this->db), 'id'));
        $this->assertSame([$ids[0]], array_column(sheetsListOutboxEvents(['limit' => '1'], $this->db), 'id'));
        $this->assertSame([$ids[0]], array_column(sheetsListOutboxEvents(['limit' => 0, 'since_id' => -5], $this->db), 'id'), 'limit clamps to 1');
        $this->assertCount(3, sheetsListOutboxEvents(['limit' => 999], $this->db));

        $a = sheetsAckOutboxEvent($ids[0], $this->bot['id'], $this->db);
        $this->assertNotNull($a['acked_at']);
        $this->assertSame($this->bot['id'], $a['acked_by_user_id']);
        $again = sheetsAckOutboxEvent($ids[0], $this->member['id'], $this->db);
        $this->assertSame($a['acked_at'], $again['acked_at']);
        $this->assertSame($this->bot['id'], $again['acked_by_user_id'], 'first ack wins');
        $this->assertSame([$ids[1], $ids[2]], array_column(sheetsListOutboxEvents(['unacked' => '1'], $this->db), 'id'));
        $this->assertCount(3, sheetsListOutboxEvents(['unacked' => 'false'], $this->db));
        $this->assertSame('outbox.not_found', $this->code(fn () => sheetsAckOutboxEvent(999, $this->bot['id'], $this->db)));
        $this->assertSame(['id' => null, 'username' => null], sheetsOutboxActor($this->db, null));
        $this->assertSame(['id' => 999, 'username' => null], sheetsOutboxActor($this->db, 999));
    }

    public function testHmacSignatureMatchesKnownVector(): void
    {
        // RFC 4231-style known answer: HMAC-SHA256(key="key", "The quick brown fox jumps over the lazy dog").
        $this->assertSame(
            'sha256=f7bc83f430538424b13298e6aa6fb143ef4d59a14946175997479dbc2d1a3cd8',
            sheetsSignWebhookPayload('key', 'The quick brown fox jumps over the lazy dog')
        );
        $body = '{"id":1,"event":"proposal.submitted"}';
        $this->assertSame('sha256=' . hash_hmac('sha256', $body, 'whsec_abc'), sheetsSignWebhookPayload('whsec_abc', $body));
    }

    public function testWebhookCrudSecretOnceAndAdminOnly(): void
    {
        $created = sheetsCreateWebhook($this->admin, ['url' => 'https://93.184.216.34/hook', 'events' => 'proposal.*, workbook.created'], $this->db);
        $this->assertMatchesRegularExpression('/^whsec_[0-9a-f]{48}$/', $created['secret']);
        $this->assertSame('93.184.216.34', $created['name']);
        $this->assertSame(['proposal.*', 'workbook.created'], $created['events']);
        $this->assertTrue($created['is_active']);
        $listed = sheetsListWebhooks($this->admin, $this->db);
        $this->assertCount(1, $listed);
        $this->assertArrayNotHasKey('secret', $listed[0]);
        $this->assertStringNotContainsString($created['secret'], (string)json_encode($listed));

        $defaults = sheetsCreateWebhook($this->admin, ['url' => 'http://93.184.216.35/', 'name' => 'Ops', 'is_active' => false], $this->db);
        $this->assertSame(['*'], $defaults['events']);
        $this->assertFalse($defaults['is_active']);

        foreach ([$this->member, $this->bot] as $who) {
            $this->assertSame('auth.forbidden', $this->code(fn () => sheetsCreateWebhook($who, ['url' => 'https://93.184.216.34/'], $this->db)));
            $this->assertSame('auth.forbidden', $this->code(fn () => sheetsListWebhooks($who, $this->db)));
            $this->assertSame('auth.forbidden', $this->code(fn () => sheetsUpdateWebhook($who, $created['id'], ['name' => 'x'], $this->db)));
            $this->assertSame('auth.forbidden', $this->code(fn () => sheetsDeleteWebhook($who, $created['id'], $this->db)));
        }

        $u = sheetsUpdateWebhook($this->admin, $created['id'], ['name' => 'Renamed', 'events' => ['*'], 'is_active' => '0', 'url' => 'https://93.184.216.36/x'], $this->db);
        $this->assertSame('Renamed', $u['name']);
        $this->assertSame(['*'], $u['events']);
        $this->assertFalse($u['is_active']);
        $this->assertSame('https://93.184.216.36/x', $u['url']);
        $this->assertArrayNotHasKey('secret', $u);
        $this->assertSame('Renamed', sheetsUpdateWebhook($this->admin, $created['id'], ['name' => '  '], $this->db)['name'], 'blank name keeps the old one');
        $this->assertSame($u['updated_at'], sheetsUpdateWebhook($this->admin, $created['id'], [], $this->db)['updated_at']);
        $this->assertSame('webhook.not_found', $this->code(fn () => sheetsUpdateWebhook($this->admin, 999, [], $this->db)));

        sheetsDeleteWebhook($this->admin, $created['id'], $this->db);
        $this->assertSame('webhook.not_found', $this->code(fn () => sheetsDeleteWebhook($this->admin, $created['id'], $this->db)));
        $this->assertCount(1, sheetsListWebhooks($this->admin, $this->db));
        $audit = array_column(sheetsListAuditLogs(['entity_type' => 'webhook'], $this->db), 'action');
        $this->assertContains('webhook.create', $audit);
        $this->assertContains('webhook.update', $audit);
        $this->assertContains('webhook.delete', $audit);
        $this->assertStringNotContainsString($created['secret'], (string)json_encode(sheetsListAuditLogs([], $this->db)));
    }

    public function testWebhookValidation(): void
    {
        $mk = fn (array $in) => sheetsCreateWebhook($this->admin, $in, $this->db);
        foreach ([null, '', 'ftp://93.184.216.34/', 'not a url', 'https://user:pw@93.184.216.34/', 'https://' . str_repeat('a', 2000) . '.com/', 'http:///x'] as $bad) {
            $this->assertSame('validation.invalid_url', $this->code(fn () => $mk(['url' => $bad])), (string)$bad);
        }
        foreach (['http://127.0.0.1/', 'http://localhost:8080/', 'http://10.0.0.5/', 'http://192.168.1.1/', 'http://[::1]/', 'http://169.254.169.254/', 'http://app.internal/', 'http://printer.local/'] as $private) {
            $this->assertSame('webhook.forbidden_target', $this->code(fn () => $mk(['url' => $private])), $private);
        }
        $this->assertSame('validation.invalid_events', $this->code(fn () => $mk(['url' => 'https://93.184.216.34/', 'events' => ['Bad Event']])));
        $this->assertSame('validation.invalid_events', $this->code(fn () => $mk(['url' => 'https://93.184.216.34/', 'events' => 5])));
        $this->assertSame('validation.invalid_events', $this->code(fn () => $mk(['url' => 'https://93.184.216.34/', 'events' => [['x']]])));
        $this->assertSame('validation.invalid_name', $this->code(fn () => $mk(['url' => 'https://93.184.216.34/', 'name' => str_repeat('n', 101)])));
        $this->assertSame(['a.b', '*'], sheetsNormalizeWebhookEvents(['a.b', '*', 'a.b']));

        putenv('SHEETS_ALLOW_LOCAL_WEBHOOKS=1');
        $this->assertSame('http://127.0.0.1:9/hook', $mk(['url' => 'http://127.0.0.1:9/hook'])['url']);
        $this->assertFalse(sheetsWebhookIsPrivateHost('93.184.216.34'));
        $this->assertTrue(sheetsWebhookIsPrivateHost('::ffff:127.0.0.1'));
        $this->assertTrue(sheetsWebhookIsPrivateHost(''));
    }

    public function testEventMatching(): void
    {
        $hook = fn (array $events) => ['events_json' => json_encode($events)];
        $this->assertTrue(sheetsWebhookMatchesEvent($hook(['*']), 'workbook.created'));
        $this->assertTrue(sheetsWebhookMatchesEvent($hook(['proposal.*']), 'proposal.accepted'));
        $this->assertFalse(sheetsWebhookMatchesEvent($hook(['proposal.*']), 'workbook.created'));
        $this->assertTrue(sheetsWebhookMatchesEvent($hook(['workbook.trashed']), 'workbook.trashed'));
        $this->assertFalse(sheetsWebhookMatchesEvent($hook(['workbook.trashed']), 'workbook.restored'));
        $this->assertFalse(sheetsWebhookMatchesEvent($hook([5]), 'workbook.restored'));
        $this->assertTrue(sheetsWebhookMatchesEvent(['events_json' => 'garbage'], 'anything'));
    }

    public function testDispatchSignsDeliversRetriesAndSkips(): void
    {
        putenv('SHEETS_ALLOW_LOCAL_WEBHOOKS=1');
        $good = sheetsCreateWebhook($this->admin, ['url' => 'http://127.0.0.1:1/good', 'events' => ['proposal.*']], $this->db);
        $bad = sheetsCreateWebhook($this->admin, ['url' => 'http://127.0.0.1:1/bad', 'events' => ['*']], $this->db);
        sheetsCreateWebhook($this->admin, ['url' => 'http://127.0.0.1:1/off', 'is_active' => false], $this->db);
        $e1 = sheetsEmitOutboxEvent($this->db, 'proposal.submitted', 'proposal', 7, ['proposal_id' => 7], $this->bot['id']);
        $calls = [];
        $badStatus = 500;
        $sender = function (string $url, array $headers, string $body, int $timeout) use (&$calls, &$badStatus): array {
            $calls[] = compact('url', 'headers', 'body');
            if (str_ends_with($url, '/bad')) {
                return $badStatus === 0 ? throw new \RuntimeException('boom') : ['status' => $badStatus, 'error' => null];
            }
            return ['status' => 204, 'error' => null];
        };

        $s = sheetsDispatchOutbox($this->db, $sender);
        $this->assertSame(['processed' => 1, 'delivered' => 0, 'failed' => 0, 'retried' => 1, 'skipped' => 0], $s);
        $this->assertCount(2, $calls);
        $first = $calls[0];
        $this->assertSame('http://127.0.0.1:1/good', $first['url']);
        $h = [];
        foreach ($first['headers'] as $line) {
            [$k, $v] = explode(': ', $line, 2);
            $h[$k] = $v;
        }
        $this->assertSame('proposal.submitted', $h['X-Sheets-Event']);
        $this->assertMatchesRegularExpression('/^\d+$/', $h['X-Sheets-Timestamp']);
        $this->assertSame(sheetsSignWebhookPayload($good['secret'], $first['body']), $h['X-Sheets-Signature']);
        $this->assertSame('application/json', $h['Content-Type']);
        $env = json_decode($first['body'], true);
        $this->assertSame(['id' => $e1, 'event' => 'proposal.submitted', 'entity_type' => 'proposal', 'entity_id' => 7, 'actor_user_id' => $this->bot['id']], array_intersect_key($env, array_flip(['id', 'event', 'entity_type', 'entity_id', 'actor_user_id'])));
        $this->assertSame(['proposal_id' => 7], $env['data']);

        $hooks = array_column(sheetsListWebhooks($this->admin, $this->db), null, 'id');
        $this->assertSame(204, $hooks[$good['id']]['last_status_code']);
        $this->assertNotNull($hooks[$good['id']]['last_delivered_at']);
        $this->assertNull($hooks[$good['id']]['last_error']);
        $this->assertSame(500, $hooks[$bad['id']]['last_status_code']);
        $this->assertSame('HTTP 500', $hooks[$bad['id']]['last_error']);
        $this->assertNull($hooks[$bad['id']]['last_delivered_at']);

        // Not yet due: nothing is re-sent.
        $calls = [];
        $this->assertSame(0, sheetsDispatchOutbox($this->db, $sender)['processed']);
        // Due again: only the failed webhook is retried (the good one already has it).
        $this->db->exec("UPDATE outbox_dispatch SET next_attempt_at = '2000-01-01T00:00:00Z'");
        $badStatus = 0;
        $s = sheetsDispatchOutbox($this->db, $sender);
        $this->assertSame(1, $s['retried']);
        $this->assertSame(['http://127.0.0.1:1/bad'], array_column($calls, 'url'));
        $this->assertSame('boom', sheetsListWebhooks($this->admin, $this->db)[1]['last_error']);
        // Exhaust attempts -> failed after 6.
        for ($i = 0; $i < 3; $i++) {
            $this->db->exec("UPDATE outbox_dispatch SET next_attempt_at = '2000-01-01T00:00:00Z'");
            sheetsDispatchOutbox($this->db, $sender);
        }
        $this->db->exec("UPDATE outbox_dispatch SET next_attempt_at = '2000-01-01T00:00:00Z'");
        $this->assertSame(1, sheetsDispatchOutbox($this->db, $sender)['failed']);
        $row = $this->db->query('SELECT status, attempts, last_error FROM outbox_dispatch')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(['status' => 'failed', 'attempts' => 6], ['status' => $row['status'], 'attempts' => (int)$row['attempts']]);
        $this->assertStringStartsWith('#' . $bad['id'] . ': ', $row['last_error']);

        // A later success path and a no-subscriber path.
        sheetsUpdateWebhook($this->admin, $bad['id'], ['is_active' => false], $this->db);
        sheetsEmitOutboxEvent($this->db, 'proposal.accepted', 'proposal', 7, [], null);
        sheetsEmitOutboxEvent($this->db, 'workbook.created', 'workbook', 1, [], null);
        $s = sheetsDispatchOutbox($this->db, $sender, 0);
        $this->assertSame(1, $s['processed'], 'limit clamps to at least 1');
        $s = sheetsDispatchOutbox($this->db, $sender, 10);
        $this->assertSame(['processed' => 1, 'delivered' => 0, 'failed' => 0, 'retried' => 0, 'skipped' => 1], $s);
        $this->assertSame(0, sheetsDispatchOutbox($this->db, $sender)['processed'], 'delivered and skipped events are not re-sent');
    }

    public function testDispatchBlocksPrivateTargetsWithoutOptIn(): void
    {
        putenv('SHEETS_ALLOW_LOCAL_WEBHOOKS=1');
        $hook = sheetsCreateWebhook($this->admin, ['url' => 'http://127.0.0.1:1/x'], $this->db);
        putenv('SHEETS_ALLOW_LOCAL_WEBHOOKS');
        sheetsEmitOutboxEvent($this->db, 'workbook.created', 'workbook', 1, [], null);
        $called = false;
        sheetsDispatchOutbox($this->db, function () use (&$called): array {
            $called = true;
            return ['status' => 200, 'error' => null];
        });
        $this->assertFalse($called);
        $this->assertSame('Blocked: private or loopback target', sheetsListWebhooks($this->admin, $this->db)[0]['last_error']);
        $this->assertSame(0, sheetsListWebhooks($this->admin, $this->db)[0]['last_status_code']);
        $this->assertSame($hook['id'], sheetsListWebhooks($this->admin, $this->db)[0]['id']);
    }

    public function testBackoffSchedule(): void
    {
        $this->assertSame(30, sheetsOutboxBackoffSeconds(1));
        $this->assertSame(60, sheetsOutboxBackoffSeconds(2));
        $this->assertSame(120, sheetsOutboxBackoffSeconds(3));
        $this->assertSame(21600, sheetsOutboxBackoffSeconds(30));
        $this->assertSame(30, sheetsOutboxBackoffSeconds(0));
    }

    public function testShapeToleratesBadJson(): void
    {
        $e = sheetsShapeOutboxEvent(['id' => 1, 'event_type' => 'x', 'entity_type' => 'y', 'entity_id' => 2, 'payload_json' => 'nope',
            'actor_user_id' => null, 'acked_at' => null, 'acked_by_user_id' => 3, 'created_at' => 't']);
        $this->assertInstanceOf(\stdClass::class, $e['payload']);
        $this->assertSame(3, $e['acked_by_user_id']);
        $w = sheetsShapeWebhook(['id' => 1, 'name' => 'n', 'url' => 'u', 'events_json' => 'bad', 'is_active' => 1, 'last_status_code' => null,
            'last_delivered_at' => null, 'last_error' => null, 'created_by_user_id' => 1, 'created_at' => 't', 'updated_at' => 't']);
        $this->assertSame(['*'], $w['events']);
    }

    public function testDispatchCliRunsAndRejectsBadArgs(): void
    {
        $tool = __DIR__ . '/../../../tools/dispatch-outbox.php';
        [$code, $out] = $this->runPhp($tool, ['--limit=5']);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Processed 0 events', $out);
        [$code, , $err] = $this->runPhp($tool, ['--bogus']);
        $this->assertSame(2, $code);
        $this->assertStringContainsString('Usage', $err);
    }
}
