<?php
declare(strict_types=1);

namespace SanctumSheets\Tests;

use GuzzleHttp\Client;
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

    /** Fresh in-memory DB with schema applied. */
    protected function memDb(): PDO
    {
        $db = new PDO('sqlite::memory:');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $db->exec('PRAGMA foreign_keys = ON');
        sheetsRunMigrations($db);
        return $db;
    }

    /**
     * Start php -S on a free loopback port against public/. The probe must hit this
     * app's health JSON so a stray listener on a guessed port cannot pass.
     * Callers MUST stop the returned process in tearDown.
     *
     * @return array{0:Process,1:string}
     */
    protected function startPublicPhpServer(array $env): array
    {
        $public = realpath(__DIR__ . '/../../public');
        if ($public === false) {
            $this->fail('public/ docroot missing');
        }
        $last = '';
        for ($attempt = 0; $attempt < 8; $attempt++) {
            $sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
            if ($sock === false) {
                $this->fail("could not bind loopback: $errstr");
            }
            $name = stream_socket_get_name($sock, false);
            fclose($sock);
            $port = (int)substr(strrchr((string)$name, ':'), 1);
            $base = "http://127.0.0.1:$port";
            $server = new Process([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', $public], null, $env);
            $server->start();
            $probe = new Client(['base_uri' => $base, 'http_errors' => false, 'timeout' => 2]);
            $deadline = microtime(true) + 5;
            while (microtime(true) < $deadline) {
                try {
                    $res = $probe->get('/api/health.php');
                    $body = json_decode((string)$res->getBody(), true);
                    if ($res->getStatusCode() === 200 && is_array($body) && ($body['app'] ?? '') === 'sanctum-sheets') {
                        return [$server, $base];
                    }
                    $last = (string)$res->getBody();
                } catch (\Throwable $e) {
                    $last = $e->getMessage();
                }
                usleep(100000);
            }
            $server->stop(1, SIGKILL);
        }
        $this->fail('server did not start: ' . $last);
    }
}
