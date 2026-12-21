<?php
declare(strict_types=1);

namespace SanctumSheets\Tests\Unit;

use PDO;
use SanctumSheets\Tests\TestCase;

final class SharingTest extends TestCase
{
    private PDO $db;
    private array $alice;
    private array $bot;
    private array $wb;

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['__sheets_test_mode'] = true;
        require_once __DIR__ . '/../../../public/includes/sharing.php';
        $this->db = $this->memDb();
        $GLOBALS['__sheets_db'] = $this->db;
        $this->alice = sheetsCreateUser(['username' => 'alice', 'email' => 'alice@example.com', 'password' => 'password-123'], $this->db);
        $this->bot = sheetsCreateUser(['username' => 'bot', 'email' => 'bot@example.com', 'account_type' => 'agent'], $this->db);
        $this->wb = sheetsCreateWorkbook(['title' => 'Budget'], $this->alice['id'], $this->db);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__sheets_test_mode']);
        parent::tearDown();
    }

    private function code(callable $fn, string $code): \SheetsDomainException
    {
        try {
            $fn();
        } catch (\SheetsDomainException $e) {
            $this->assertSame($code, $e->errorCode, $e->getMessage());
            return $e;
        }
        $this->fail("expected $code");
    }

    private function sql(string $q): mixed
    {
        return $this->db->query($q)->fetchColumn();
    }

    public function testCreateRotateGetRevokeAndAuditPrefixOnly(): void
    {
        $off = sheetsGetShare($this->db, $this->wb['id']);
        $this->assertSame(['workbook_id' => $this->wb['id'], 'title' => 'Budget', 'slug' => 'budget', 'share_token' => null,
            'share_url' => null, 'share_expires_at' => null, 'active' => false], $off);

        $s = sheetsEnableShare($this->db, $this->alice, $this->wb['id']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $s['share_token']);
        $this->assertSame('/share.php?token=' . $s['share_token'], $s['share_url']);
        $this->assertNull($s['share_expires_at']);
        $this->assertTrue($s['active']);
        $this->assertFalse($s['rotated']);
        $this->assertSame($s['share_token'], sheetsGetShare($this->db, $this->wb['id'])['share_token']);
        $this->assertSame(1, (int)$this->sql('SELECT version FROM workbooks WHERE id = ' . $this->wb['id']), 'sharing never bumps the version');
        $this->assertSame(1, (int)$this->sql('SELECT COUNT(*) FROM sheet_revisions'));

        $r = sheetsEnableShare($this->db, $this->alice, $this->wb['id'], ['expires_in_hours' => 168]);
        $this->assertTrue($r['rotated']);
        $this->assertNotSame($s['share_token'], $r['share_token']);
        $this->assertNull(sheetsLookupShareToken($s['share_token'], $this->db), 'the old token is dead after rotate');
        $this->assertSame($this->wb['id'], (int)sheetsLookupShareToken($r['share_token'], $this->db)['id']);
        $expires = strtotime($r['share_expires_at']);
        $this->assertEqualsWithDelta(time() + 7 * 86400, $expires, 5);

        $audit = sheetsListAuditLogs(['entity_type' => 'workbook'], $this->db);
        $this->assertSame(['workbook.share_enable', 'workbook.share_enable'], array_column($audit, 'action'));
        $this->assertSame(substr($r['share_token'], 0, 6), $audit[0]['details']['token_prefix']);
        $this->assertTrue($audit[0]['details']['rotated']);
        $all = (string)$this->db->query('SELECT group_concat(details_json) FROM audit_logs')->fetchColumn();
        $this->assertStringNotContainsString($r['share_token'], $all);
        $this->assertStringNotContainsString($s['share_token'], $all);

        $this->assertSame(['workbook_id' => $this->wb['id'], 'revoked' => true], sheetsRevokeShare($this->db, $this->alice, $this->wb['id']));
        $this->assertNull(sheetsLookupShareToken($r['share_token'], $this->db));
        $this->assertNull(sheetsGetShare($this->db, $this->wb['id'])['share_token']);
        $this->assertSame(['workbook_id' => $this->wb['id'], 'revoked' => false], sheetsRevokeShare($this->db, $this->alice, $this->wb['id']));
        $audit = sheetsListAuditLogs(['action' => 'workbook.share_revoke'], $this->db);
        $this->assertSame([false, true], array_column(array_column($audit, 'details'), 'was_shared'));
        $this->assertNull($audit[0]['details']['token_prefix']);

        $this->code(fn() => sheetsGetShare($this->db, 999), 'workbook.not_found');
        $this->code(fn() => sheetsEnableShare($this->db, $this->alice, 999), 'workbook.not_found');
    }

    public function testExpiryRules(): void
    {
        $at = sheetsEnableShare($this->db, $this->alice, $this->wb['id'], ['expires_at' => '2099-01-02T03:04:05+02:00']);
        $this->assertSame('2099-01-02T01:04:05Z', $at['share_expires_at']);
        $h = sheetsEnableShare($this->db, $this->alice, $this->wb['id'], ['expires_in_hours' => '720', 'expires_at' => '']);
        $this->assertEqualsWithDelta(time() + 30 * 86400, strtotime($h['share_expires_at']), 5);
        $this->assertNull(sheetsEnableShare($this->db, $this->alice, $this->wb['id'], ['expires_in_hours' => '', 'expires_at' => null])['share_expires_at']);

        foreach ([0, 8761, '1.5', 'abc', -3, 2.0] as $bad) {
            $this->code(fn() => sheetsEnableShare($this->db, $this->alice, $this->wb['id'], ['expires_in_hours' => $bad]), 'validation.invalid_expires_in_hours');
        }
        $this->assertNotNull(sheetsShareExpiry(['expires_in_hours' => 8760]));
        $this->code(fn() => sheetsEnableShare($this->db, $this->alice, $this->wb['id'], ['expires_at' => '2001-01-01T00:00:00Z']), 'validation.invalid_expires_at');
        $this->code(fn() => sheetsEnableShare($this->db, $this->alice, $this->wb['id'], ['expires_at' => 'next week']), 'validation.invalid_expires_at');
        $this->code(fn() => sheetsEnableShare($this->db, $this->alice, $this->wb['id'], ['expires_at' => '2099-13-45T99:00:00Z']), 'validation.invalid_expires_at');
        $this->code(fn() => sheetsEnableShare($this->db, $this->alice, $this->wb['id'], ['expires_at' => ['x']]), 'validation.invalid_expires_at');
    }

    public function testLookupRefusesUnknownMalformedExpiredRevokedAndTrashed(): void
    {
        $tok = sheetsEnableShare($this->db, $this->alice, $this->wb['id'])['share_token'];
        $this->assertSame('Budget', sheetsLookupShareToken($tok)['title'], 'defaults to the app DB');
        $this->assertNull(sheetsLookupShareToken('', $this->db));
        $this->assertNull(sheetsLookupShareToken('short', $this->db));
        $this->assertNull(sheetsLookupShareToken("$tok' OR 1=1 --", $this->db));
        $this->assertNull(sheetsLookupShareToken(str_repeat('0', 32), $this->db));
        $this->assertNull(sheetsLookupShareToken(strtoupper($tok) === $tok ? 'x' . $tok : strtoupper($tok), $this->db));

        $this->db->prepare('UPDATE workbooks SET share_expires_at = :e WHERE id = :id')->execute([':e' => '2001-01-01T00:00:00Z', ':id' => $this->wb['id']]);
        $this->assertNull(sheetsLookupShareToken($tok, $this->db), 'expired');
        $expired = sheetsGetShare($this->db, $this->wb['id']);
        $this->assertSame($tok, $expired['share_token'], 'an expired link keeps its stored token');
        $this->assertFalse($expired['active']);
        $this->assertSame([], sheetsListShares($this->db));

        $tok = sheetsEnableShare($this->db, $this->alice, $this->wb['id'])['share_token'];
        sheetsTrashWorkbook($this->wb['id'], $this->alice['id'], null, $this->db);
        $this->assertNull(sheetsLookupShareToken($tok, $this->db), 'trashed');
        $this->assertFalse(sheetsGetShare($this->db, $this->wb['id'])['active']);
        $this->code(fn() => sheetsEnableShare($this->db, $this->alice, $this->wb['id']), 'workbook.trashed');
        $this->assertTrue(sheetsRevokeShare($this->db, $this->alice, $this->wb['id'])['revoked'], 'a trashed workbook can still be turned off');
    }

    public function testListSharesActiveOnly(): void
    {
        $a = sheetsEnableShare($this->db, $this->alice, $this->wb['id'], ['expires_in_hours' => 1]);
        $b = sheetsCreateWorkbook(['title' => 'Plans'], $this->alice['id'], $this->db);
        $bs = sheetsEnableShare($this->db, $this->alice, $b['id']);
        $c = sheetsCreateWorkbook(['title' => 'Old'], $this->alice['id'], $this->db);
        sheetsEnableShare($this->db, $this->alice, $c['id']);
        $this->db->exec("UPDATE workbooks SET share_expires_at = '2001-01-01T00:00:00Z' WHERE id = " . $c['id']);
        sheetsCreateWorkbook(['title' => 'Never'], $this->alice['id'], $this->db);
        $list = sheetsListShares($this->db);
        $this->assertEqualsCanonicalizing([$a['share_token'], $bs['share_token']], array_column($list, 'share_token'));
        $this->assertTrue($list[0]['active']);

        $wbs = array_column(sheetsListWorkbooks(['include_share' => true], $this->db), null, 'title');
        $this->assertSame($bs['share_token'], $wbs['Plans']['share_token']);
        $this->assertSame($bs['share_url'], $wbs['Plans']['share_url']);
        $this->assertTrue($wbs['Plans']['share_active']);
        $this->assertNull($wbs['Never']['share_token']);
        $this->assertFalse($wbs['Old']['share_active']);
        $this->assertArrayNotHasKey('share_token', sheetsListWorkbooks([], $this->db)[0], 'share fields are opt-in');
        $this->assertArrayNotHasKey('share_token', sheetsGetWorkbook($b['id'], false, $this->db));
    }

    public function testAgentShareGate(): void
    {
        $id = $this->wb['id'];
        $this->code(fn() => sheetsEnableShare($this->db, $this->bot, $id), 'policy.share_denied');
        $this->code(fn() => sheetsRevokeShare($this->db, $this->bot, $id), 'policy.share_denied');
        sheetsSetAgentPolicy($this->bot['id'], null, 'read_only', $this->db, true);
        $this->assertFalse(sheetsCanShare($this->bot, $id, $this->db), 'read_only never shares');
        sheetsSetAgentPolicy($this->bot['id'], null, 'propose', $this->db, false);
        $this->assertFalse(sheetsCanShare($this->bot, $id, $this->db), 'allow_public_share off');
        sheetsSetAgentPolicy($this->bot['id'], null, 'propose', $this->db, true);
        $s = sheetsEnableShare($this->db, $this->bot, $id);
        $this->assertTrue($s['active']);
        sheetsSetAgentPolicy($this->bot['id'], $id, 'full_manage', $this->db, false);
        $this->code(fn() => sheetsEnableShare($this->db, $this->bot, $id), 'policy.share_denied');
        sheetsSetAgentPolicy($this->bot['id'], $id, 'full_manage', $this->db, true);
        $this->assertTrue(sheetsRevokeShare($this->db, $this->bot, $id)['revoked']);
        $this->assertTrue(sheetsCanShare($this->alice, $id, $this->db));
    }

    public function testHelpers(): void
    {
        $this->assertSame('/share.php?token=abc', sheetsShareUrl('abc'));
        $this->assertTrue(sheetsShareTokenLooksValid(str_repeat('a', 16)));
        $this->assertFalse(sheetsShareTokenLooksValid(str_repeat('a', 129)));
        $row = ['share_token' => 't', 'share_expires_at' => null, 'trashed_at' => null];
        $this->assertTrue(sheetsShareIsActive($row));
        $this->assertSame(['share_token' => 't', 'share_url' => '/share.php?token=t', 'share_expires_at' => null, 'share_active' => true],
            sheetsWorkbookShareFields($row + ['id' => 1, 'title' => 'T', 'slug' => 't']));
        $this->assertSame('2026-06-01T00:00:00Z', sheetsNormalizeUtc('2026-06-01', 'expires_at'));
    }
}
