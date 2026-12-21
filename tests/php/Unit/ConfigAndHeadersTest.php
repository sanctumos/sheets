<?php
declare(strict_types=1);

namespace SanctumSheets\Tests\Unit;

use SanctumSheets\Tests\TestCase;

final class ConfigAndHeadersTest extends TestCase
{
    public function testEnvHelpers(): void
    {
        putenv('SHEETS_T_A');
        $this->assertSame('d', sheetsEnv('SHEETS_T_A', 'd'));
        putenv('SHEETS_T_A=x');
        $this->assertSame('x', sheetsEnv('SHEETS_T_A', 'd'));
        putenv('SHEETS_T_A=');
        $this->assertNull(sheetsEnv('SHEETS_T_A'));

        $this->assertFalse(sheetsEnvBool('SHEETS_T_B'));
        $this->assertTrue(sheetsEnvBool('SHEETS_T_B', true));
        putenv('SHEETS_T_B=On');
        $this->assertTrue(sheetsEnvBool('SHEETS_T_B'));
        putenv('SHEETS_T_B=no');
        $this->assertFalse(sheetsEnvBool('SHEETS_T_B', true));

        $this->assertSame(7, sheetsEnvInt('SHEETS_T_C', 7));
        putenv('SHEETS_T_C=42');
        $this->assertSame(42, sheetsEnvInt('SHEETS_T_C', 7));
        putenv('SHEETS_T_C=abc');
        $this->assertSame(7, sheetsEnvInt('SHEETS_T_C', 7));
        putenv('SHEETS_T_A');
        putenv('SHEETS_T_B');
        putenv('SHEETS_T_C');
    }

    public function testConstantsDefaults(): void
    {
        $this->assertFalse(SHEETS_COMPANION_ENABLED);
        $this->assertSame('Companion', SHEETS_COMPANION_NAME);
        $this->assertSame('0.1.0', SHEETS_APP_VERSION);
        $this->assertDirectoryExists(SHEETS_ROOT . '/public');
    }

    public function testSecurityHeaderList(): void
    {
        $web = sheetsSecurityHeaderList();
        $this->assertContains('X-Content-Type-Options: nosniff', $web);
        $this->assertNotContains('Cache-Control: no-store', $web);
        $this->assertContains('Cache-Control: no-store', sheetsSecurityHeaderList(true));
    }

    public function testSendHeadersNoThrow(): void
    {
        // CLI: headers_sent() may be true once output starts; either branch must be safe.
        sheetsSendSecurityHeaders(true);
        $this->addToAssertionCount(1);
    }
}
