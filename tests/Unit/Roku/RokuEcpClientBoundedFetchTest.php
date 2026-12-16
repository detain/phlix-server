<?php

/**
 * Phlix test suite component: Roku.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Roku;

use Phlix\Roku\RokuEcpClient;
use PHPUnit\Framework\TestCase;

/**
 * Pins the bounded read on RokuEcpClient's blocking transport (devices-001
 * FUZZ clause): an over-cap body must surface as a null fetch (callers throw
 * their existing connect failure) rather than buffering an attacker-sized
 * response into memory. A normal small ECP reply still parses.
 *
 * Fixture pattern follows the house php -S loopback precedent
 * (tests/Unit/Server/Integrations/Trakt/HttpClientStatusTest.php, S315 law:
 * `exec ` prefix is load-bearing so proc_terminate reaches php -S itself).
 */
final class RokuEcpClientBoundedFetchTest extends TestCase
{
    /** @var resource|null */
    private $serverProc = null;

    private int $serverPort = 0;

    private string $serverDir = '';

    #[\Override]
    protected function tearDown(): void
    {
        $this->stopServer();
        parent::tearDown();
    }

    public function testSmallEcpResponseStillParsesThroughTheBoundedReader(): void
    {
        $client = new RokuEcpClient('127.0.0.1', $this->startServer());

        $info = $client->getDeviceInfo();

        $this->assertSame('UnitRoku', $info['friendlyName']);
    }

    public function testBlockingBodyBeyondTheSizeCapYieldsNull(): void
    {
        $port = $this->startServer();
        $client = new RokuEcpClient('127.0.0.1', $port);

        $method = new \ReflectionMethod(RokuEcpClient::class, 'fetchBlocking');

        $body = $method->invoke($client, 'GET', "http://127.0.0.1:{$port}/huge", null);

        $this->assertNull($body, 'an over-cap response must be refused, not buffered');
    }

    private function startServer(): int
    {
        if ($this->serverProc !== null) {
            return $this->serverPort;
        }

        $this->serverDir = sys_get_temp_dir() . '/phlix_roku_fetch_' . uniqid('', true);
        mkdir($this->serverDir, 0775, true);
        file_put_contents($this->serverDir . '/router.php', $this->routerScript());

        $lastError = '';
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $port = $this->freePort();
            $out = $this->serverDir . "/server-{$attempt}.out";

            $cmd = 'exec ' . implode(' ', array_map('escapeshellarg', [
                PHP_BINARY,
                '-S',
                "127.0.0.1:{$port}",
                $this->serverDir . '/router.php',
            ]));

            $proc = proc_open(
                $cmd,
                [0 => ['file', '/dev/null', 'r'], 1 => ['file', $out, 'w'], 2 => ['file', $out, 'a']],
                $pipes,
            );
            $this->assertIsResource($proc, 'proc_open() refused to start the roku fetch fixture server');
            $this->serverProc = $proc;
            $this->serverPort = $port;

            if ($this->waitForReady()) {
                return $port;
            }

            $lastError = "port {$port}: " . (is_file($out) ? (string) file_get_contents($out) : '(no output)');
            $this->stopServer();
        }

        $this->fail("the roku fetch fixture server never became ready.\n{$lastError}");
    }

    private function routerScript(): string
    {
        return <<<'PHP'
<?php
$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? '';
if ($uri === '/query/device-info') {
    header('Content-Type: application/xml');
    echo '<info><friendlyName>UnitRoku</friendlyName><modelName>Unit</modelName></info>';
    exit;
}
if ($uri === '/huge') {
    header('Content-Type: application/xml');
    // Past LanEndpointGuard::MAX_RESPONSE_BYTES (1 MiB): the bounded reader
    // must abort on this body, so the arm streams well over the cap.
    echo '<root><blob>' . str_repeat('b', 1500000) . '</blob></root>';
    exit;
}
if ($uri === '/ready') {
    echo 'PAYLOAD-OK';
    exit;
}
http_response_code(500);
echo 'unexpected arm';
PHP;
    }

    private function waitForReady(): bool
    {
        $deadline = microtime(true) + 10.0;
        $context = stream_context_create(['http' => ['timeout' => 1.0, 'ignore_errors' => true]]);
        while (microtime(true) < $deadline) {
            if ($this->serverProc !== null && proc_get_status($this->serverProc)['running'] === false) {
                return false;
            }
            $body = @file_get_contents("http://127.0.0.1:{$this->serverPort}/ready", false, $context);
            if ($body === 'PAYLOAD-OK') {
                return true;
            }
            usleep(100_000);
        }

        return false;
    }

    private function stopServer(): void
    {
        if ($this->serverProc === null) {
            return;
        }
        $status = proc_get_status($this->serverProc);
        if ($status['running'] === true) {
            proc_terminate($this->serverProc, SIGTERM);
            $deadline = microtime(true) + 5.0;
            while (microtime(true) < $deadline && proc_get_status($this->serverProc)['running'] === true) {
                usleep(50_000);
            }
            if (proc_get_status($this->serverProc)['running'] === true) {
                proc_terminate($this->serverProc, SIGKILL);
                usleep(200_000);
            }
        }
        proc_close($this->serverProc);
        $this->serverProc = null;

        if ($this->serverDir !== '') {
            foreach (glob($this->serverDir . '/*') ?: [] as $file) {
                unlink($file);
            }
            @rmdir($this->serverDir);
            $this->serverDir = '';
        }
    }

    private function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $this->assertIsResource($socket, "could not reserve a port: {$errstr} ({$errno})");
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);
        $this->assertGreaterThan(0, $port);

        return $port;
    }
}
