<?php
declare(strict_types=1);

namespace SanctumSheets\Tests;

use PDO;
use PHPUnit\Framework\TestCase as BaseTestCase;
use Symfony\Component\Process\Process;

abstract class TestCase extends BaseTestCase
{
    protected string $tmpDir;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../public/includes/database.php';
        require_once __DIR__ . '/../../public/includes/security_headers.php';
        $this->tmpDir = sys_get_temp_dir() . '/sanctum-sheets-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0775, true);
    }

    protected function tearDown(): void
    {
        sheetsResetDb();
        foreach (glob($this->tmpDir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->tmpDir);
        parent::tearDown();
    }

    /** Fresh isolated file-backed SQLite DB (migrated) unique to this test. */
    protected function tempDb(string $name = 'test.db'): PDO
    {
        return sheetsOpenDb($this->tmpDir . '/' . $name);
    }

    /** @return array{0:int,1:string,2:string} exit code, stdout, stderr */
    protected function runPhp(string $script, array $args = [], array $env = []): array
    {
        $p = new Process(
            array_merge([PHP_BINARY, $script], $args),
            null,
            array_merge(['SHEETS_DB_PATH' => $this->tmpDir . '/cli.db'], $env)
        );
        $p->run();
        return [$p->getExitCode(), $p->getOutput(), $p->getErrorOutput()];
    }

    /** @return array{0:int,1:string,2:string} */
    protected function runCli(array $args, array $env = []): array
    {
        return $this->runPhp(__DIR__ . '/../../tools/bootstrap-admin.php', $args, $env);
    }

    /** @return array{0:int,1:string,2:string} */
    protected function runApi(string $name, array $env = []): array
    {
        return $this->runPhp(__DIR__ . '/../../public/api/' . $name . '.php', [], $env);
    }
}
