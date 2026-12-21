<?php
declare(strict_types=1);

namespace SanctumSheets\Tests\Unit;

use PDO;
use SanctumSheets\Tests\TestCase;

final class RateLimitTest extends TestCase
{
    private PDO $db;

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['__sheets_test_mode'] = true;
        require_once __DIR__ . '/../../../public/includes/rate_limit.php';
        $this->db = $this->memDb();
        $GLOBALS['__sheets_db'] = $this->db;
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__sheets_test_mode'], $GLOBALS['__sheets_rate_limits']);
        putenv('SHEETS_RATE_LIMIT_EXPORT');
        parent::tearDown();
    }

    private function hits(): int
    {
        return (int)$this->db->query('SELECT COUNT(*) FROM rate_limits')->fetchColumn();
    }

    public function testCapsComeFromGlobalsThenEnvThenDefaults(): void
    {
        $this->assertSame(60, sheetsRateLimitMax('share'));
        $this->assertSame(30, sheetsRateLimitMax('export'));
        $this->assertSame(20, sheetsRateLimitMax('import'));
        $this->assertSame(60, sheetsRateLimitMax('preview'));
        $this->assertSame(60, sheetsRateLimitMax('unknown'));
        $this->assertSame(5, sheetsRateLimitMax('unknown', 5));
        putenv('SHEETS_RATE_LIMIT_EXPORT=7');
        $this->assertSame(7, sheetsRateLimitMax('export'));
        $GLOBALS['__sheets_rate_limits'] = ['export' => 2];
        $this->assertSame(2, sheetsRateLimitMax('export'));
        $GLOBALS['__sheets_rate_limits'] = ['export' => 0];
        $this->assertSame(7, sheetsRateLimitMax('export'), 'a non-positive hook is ignored');
    }

    public function testSlidingWindowTripsAtTheLoweredCapAndDeniedHitsAreNotRecorded(): void
    {
        $GLOBALS['__sheets_rate_limits'] = ['share' => 2];
        $t = 1_800_000_000;
        $a = sheetsRequireUserHourlyLimit($this->db, 'share', 7, null, $t);
        $this->assertSame(['allowed' => true, 'limit' => 2, 'remaining' => 1, 'retry_after' => 0, 'reset_at' => $t + 3600], $a);
        sheetsRequireUserHourlyLimit($this->db, 'share', 7, null, $t + 10);
        try {
            sheetsRequireUserHourlyLimit($this->db, 'share', 7, null, $t + 100);
            $this->fail('expected 429');
        } catch (\SheetsRateLimitExceededException $e) {
            $this->assertSame('rate_limit.exceeded', $e->errorCode);
            $this->assertSame(3500, $e->retryAfter);
            $this->assertSame($t + 3600, $e->resetAt);
            $this->assertSame(['retry_after' => 3500, 'reset_at' => $t + 3600], $e->details);
            $this->assertInstanceOf(\SheetsRateLimitedException::class, $e);
        }
        $this->assertSame(2, $this->hits(), 'the denied hit is not recorded');
        $this->assertTrue(sheetsRequireUserHourlyLimit($this->db, 'share', 8, null, $t + 100)['allowed'], 'buckets are per user');
        $this->assertTrue(sheetsCheckRateLimit($this->db, 'share:7', 2, 3600, $t + 3600)['allowed'], 'the oldest hit slid out');
        $this->assertFalse(sheetsCheckRateLimit($this->db, 'share:7', 2, 3600, $t + 3601)['allowed']);
        sheetsCheckRateLimit($this->db, 'other', 5, 60, $t + 90000);
        $this->assertSame(1, $this->hits(), 'hits older than a day are swept');
    }

    public function testInvalidParametersAndTableCreationIsIdempotent(): void
    {
        sheetsEnsureRateLimitTable($this->db);
        sheetsEnsureRateLimitTable($this->db);
        $this->assertSame(0, $this->hits());
        foreach ([['', 1, 1], ['k', 0, 1], ['k', 1, 0]] as [$k, $m, $w]) {
            try {
                sheetsCheckRateLimit($this->db, $k, $m, $w);
                $this->fail('expected InvalidArgumentException');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertTrue(sheetsCheckRateLimit($this->db, 'k', 1, 1)['allowed']);
    }

    public function testApiHandlerAddsRetryAfterAndDelegatesEverythingElse(): void
    {
        try {
            sheetsApiHandleExceptionRl(new \SheetsRateLimitExceededException(42, 1234));
            $this->fail('expected response');
        } catch (\SheetsApiResponse $r) {
            $this->assertSame(429, $r->status);
            $this->assertSame(['Retry-After' => '42'], $r->extraHeaders);
            $this->assertSame('rate_limit.exceeded', $r->body['error_object']['code']);
            $this->assertSame(['retry_after' => 42, 'reset_at' => 1234], $r->body['error_object']['details']);
        }
        try {
            sheetsApiHandleExceptionRl(new \SheetsNotFoundException('Nope.', 'table.not_found'));
            $this->fail('expected response');
        } catch (\SheetsApiResponse $r) {
            $this->assertSame(404, $r->status);
            $this->assertSame('table.not_found', $r->body['error_object']['code']);
        }
    }
}
