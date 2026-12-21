<?php
declare(strict_types=1);

namespace SanctumSheets\Tests\Unit;

use PDO;
use SanctumSheets\Tests\TestCase;

final class AgentPoliciesTest extends TestCase
{
    private PDO $db;
    private array $human;
    private array $bot;
    private int $wb;

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['__sheets_test_mode'] = true;
        $_SESSION = [];
        $_SERVER = ['REQUEST_METHOD' => 'GET'];
        $_GET = [];
        $_POST = [];
        require_once __DIR__ . '/../../../public/includes/workbooks.php';
        $this->db = $this->memDb();
        $GLOBALS['__sheets_db'] = $this->db;
        $this->human = sheetsCreateUser(['username' => 'alice', 'email' => 'alice@example.com', 'password' => 'password-123', 'role' => 'admin'], $this->db);
        $this->bot = sheetsCreateUser(['username' => 'bot', 'email' => 'bot@example.com', 'account_type' => 'agent'], $this->db);
        $this->wb = sheetsCreateWorkbook(['title' => 'Budget'], $this->human['id'], $this->db)['id'];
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

    public function testNewAgentSeedsProposeAndMax20(): void
    {
        $row = sheetsGetPolicyRow($this->bot['id'], null, $this->db);
        $this->assertSame('propose', $row['level']);
        $this->assertSame(20, $row['max_proposals_per_hour']);
        $this->assertFalse($row['allow_public_share']);
        $this->assertNull($row['workbook_id']);
    }

    public function testMissingRowResolvesProposeAndDefaults(): void
    {
        $this->db->exec('DELETE FROM agent_policies');
        $this->assertSame('propose', sheetsResolveAgentPolicyLevel($this->bot['id'], $this->wb, $this->db));
        $this->assertSame(20, sheetsResolveAgentMaxProposalsPerHour($this->bot['id'], $this->wb, $this->db));
        $this->assertFalse(sheetsResolveAgentAllowPublicShare($this->bot['id'], null, $this->db));
        $this->assertNull(sheetsGetPolicyRow($this->bot['id'], null, $this->db));
        $this->assertFalse(sheetsCanWriteCanonical($this->bot, $this->wb, $this->db));
    }

    public function testHumanUnconstrained(): void
    {
        $this->assertTrue(sheetsCanWriteCanonical($this->human, $this->wb, $this->db));
        sheetsRequireCanonicalWrite($this->human, null, $this->db);
    }

    public function testWorkbookOverrideGrantAndDeny(): void
    {
        $b = $this->bot['id'];
        sheetsSetAgentPolicy($b, $this->wb, 'full_manage', $this->db, true, 5);
        $this->assertTrue(sheetsCanWriteCanonical($this->bot, $this->wb, $this->db));
        $this->assertFalse(sheetsCanWriteCanonical($this->bot, null, $this->db));
        $this->assertSame(5, sheetsResolveAgentMaxProposalsPerHour($b, $this->wb, $this->db));
        $this->assertSame(20, sheetsResolveAgentMaxProposalsPerHour($b, null, $this->db));
        $this->assertTrue(sheetsResolveAgentAllowPublicShare($b, $this->wb, $this->db));
        $this->assertFalse(sheetsResolveAgentAllowPublicShare($b, null, $this->db));

        sheetsSetAgentPolicy($b, null, 'full_manage', $this->db);
        sheetsSetAgentPolicy($b, $this->wb, 'read_only', $this->db);
        $this->assertFalse(sheetsCanWriteCanonical($this->bot, $this->wb, $this->db));
        $this->assertTrue(sheetsCanWriteCanonical($this->bot, null, $this->db));
        $this->assertSame('policy.write_denied', $this->code(fn () => sheetsRequireCanonicalWrite($this->bot, $this->wb, $this->db)));
    }

    public function testSetIsIdempotentAndKeepsOmittedFields(): void
    {
        $b = $this->bot['id'];
        $a = sheetsSetAgentPolicy($b, $this->wb, 'propose', $this->db);
        $this->assertSame(20, $a['max_proposals_per_hour']);
        $this->assertFalse($a['allow_public_share']);
        $c = sheetsSetAgentPolicy($b, $this->wb, 'propose', $this->db, true, 77);
        $d = sheetsSetAgentPolicy($b, $this->wb, 'full_manage', $this->db);
        $this->assertSame($a['id'], $c['id']);
        $this->assertSame($a['id'], $d['id']);
        $this->assertSame(77, $d['max_proposals_per_hour']);
        $this->assertTrue($d['allow_public_share']);
        $e = sheetsSetAgentPolicy($b, $this->wb, 'full_manage', $this->db, false, 1000);
        $this->assertFalse($e['allow_public_share']);
        $this->assertSame(1000, $e['max_proposals_per_hour']);
        $this->assertCount(2, sheetsListAgentPolicies($b, $this->db));
    }

    public function testValidation(): void
    {
        $b = $this->bot['id'];
        $this->assertSame('validation.invalid_level', $this->code(fn () => sheetsSetAgentPolicy($b, null, 'admin', $this->db)));
        $this->assertSame('validation.not_agent', $this->code(fn () => sheetsSetAgentPolicy($this->human['id'], null, 'propose', $this->db)));
        $this->assertSame('user.not_found', $this->code(fn () => sheetsSetAgentPolicy(9999, null, 'propose', $this->db)));
        $this->assertSame('workbook.not_found', $this->code(fn () => sheetsSetAgentPolicy($b, 9999, 'propose', $this->db)));
        foreach ([0, 1001, -3] as $bad) {
            $this->assertSame('validation.invalid_max_proposals_per_hour', $this->code(fn () => sheetsSetAgentPolicy($b, null, 'propose', $this->db, null, $bad)));
        }
        $this->assertSame(1, sheetsSetAgentPolicy($b, null, 'propose', $this->db, null, 1)['max_proposals_per_hour']);
    }

    public function testListOrderAndFilter(): void
    {
        $bot2 = sheetsCreateUser(['username' => 'bot2', 'email' => 'bot2@example.com', 'account_type' => 'agent'], $this->db);
        sheetsSetAgentPolicy($this->bot['id'], $this->wb, 'read_only', $this->db);
        $all = sheetsListAgentPolicies(null, $this->db);
        $this->assertCount(3, $all);
        $this->assertNull($all[0]['workbook_id']);
        $this->assertSame($this->wb, $all[1]['workbook_id']);
        $this->assertSame($bot2['id'], $all[2]['agent_user_id']);
        $this->assertCount(1, sheetsListAgentPolicies($bot2['id'], $this->db));
    }

    public function testMigrationFixesOnlyUntouchedSeededRows(): void
    {
        $untouched = $this->bot['id'];
        $raised = sheetsCreateUser(['username' => 'bot3', 'email' => 'bot3@example.com', 'account_type' => 'agent'], $this->db)['id'];
        $this->db->exec('UPDATE agent_policies SET max_proposals_per_hour = 60');
        $pid = (int)$this->db->query("SELECT id FROM agent_policies WHERE agent_user_id = $raised")->fetchColumn();
        sheetsAuditLog(null, 'agent_policy.set', 'agent_policy', $pid, [], null, $this->db);
        $sql = file_get_contents(SHEETS_MIGRATIONS_DIR . '/002_agent_policy_defaults.sql');
        $this->db->exec($sql);
        $this->db->exec($sql);
        $this->assertSame(20, sheetsGetPolicyRow($untouched, null, $this->db)['max_proposals_per_hour']);
        $this->assertSame(60, sheetsGetPolicyRow($raised, null, $this->db)['max_proposals_per_hour']);
    }
}
